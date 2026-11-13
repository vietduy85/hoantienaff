<?php

namespace App\Services\AddLiveTag;

use App\Models\AffiliateAccount;
use App\Models\AffiliateCache;
use App\Models\AffiliateOrderItem;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Affiliate\AffiliateSubId;
use App\Services\AffiliateCacheService;
use App\Services\ProductDataService;
use App\Services\ShopeeCsvParser;
use App\Services\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * PHASE 1: compare AddLiveTag-normalized rows against affiliate_order_items
 * and (optionally) apply SAFE row updates.
 *
 * Hard rules (Phase 1 — plan()/apply()):
 *  - never creates/updates WalletTransactions
 *  - never calls WalletService
 *  - never touches finalized_at / locked_at / reversed_at / final_cashback_amount
 *  - never rewrites rows that already have a completed cashback credit
 *  - never overwrites an existing user mapping on conflict (report only)
 *  - never downgrades a completed row when API still reports paid/unpaid
 *
 * PHASE 2 (credit()): the ONLY place in this class that touches the wallet.
 * Called exclusively by affiliate:sync-all step 5 AFTER apply(). Credits cashback
 * via WalletService::creditCashback() for rows that are completed + cashback>0 +
 * user resolved + not already credited/locked/finalized/reversed. Cancelled rows
 * never receive a NEW credit and no reversal is ever performed (spec §5).
 * USER_CONFLICT entries are skipped and reported (never silently remapped).
 */
class ConversionsImporter
{
    public const ACTION_CREATE = 'create';

    public const ACTION_UPDATE = 'update';

    public const ACTION_PROTECTED = 'protected';

    public const ACTION_UNCHANGED = 'unchanged';

    public const ACTION_NO_DOWNGRADE = 'no_downgrade';

    public const ACTION_USER_CONFLICT = 'user_mapping_conflict';

    public const SOURCE_FILE = 'addlivetag-api';

    /** Existing DB rows whose affiliate_status counts as completed. */
    private const COMPLETED_STATUS = 'Hoàn thành';

    public function __construct(
        private readonly ShopeeCsvParser $parser,
    ) {}

    /**
     * @param  array  $normalizedRows  flat normalized rows from ConversionsNormalizer
     * @return array{
     *   plan: list<array>,
     *   overlap_groups: int,
     *   overlap_orders: list<string>,
     *   counts: array<string,int>,
     *   user_conflicts: list<array>,
     *   sub_id_mismatches: list<array>,
     *   mcn_fee_rows: int
     * }
     */
    public function plan(array $normalizedRows, string $importBatch, ?int $affiliateAccountId = null): array
    {
        $groups = [];
        foreach ($normalizedRows as $i => $row) {
            $key = $row['order_id'].'|'.$row['item_id'];
            $groups[$key]['rows'][] = $row;
            $groups[$key]['indexes'][] = $i;
        }

        $overlapGroups = [];
        foreach ($groups as $key => $group) {
            if (count($group['rows']) > 1) {
                $overlapGroups[$key] = true;
            }
        }

        $overlapOrders = array_values(array_unique(array_map(
            static fn (string $k): string => explode('|', $k, 2)[0],
            array_keys($overlapGroups)
        )));
        sort($overlapOrders);

        $existing = $this->loadExisting(array_keys($groups));
        $creditedIds = $this->loadCreditedIds($existing);
        $accountsByUsername = AffiliateOrderItem::hasAccountColumn() ? AffiliateAccount::idsByShopeeUsername() : [];

        $plan = [];
        $counts = [
            self::ACTION_CREATE => 0,
            self::ACTION_UPDATE => 0,
            self::ACTION_PROTECTED => 0,
            self::ACTION_UNCHANGED => 0,
            self::ACTION_NO_DOWNGRADE => 0,
            self::ACTION_USER_CONFLICT => 0,
        ];
        $userConflicts = [];
        $subIdMismatches = [];
        $mcnFeeRows = 0;

        foreach ($groups as $key => $group) {
            [$orderSn, $itemId] = explode('|', $key, 2);

            // Descriptive fields: deterministic LAST-WINS / final-line preference.
            $row = end($group['rows']);
            $rowIndex = end($group['indexes']);

            // Quantity/value/commission: SUM the lines. AddLiveTag has no model_id,
            // so an order buying several variants of one item comes back as one
            // line per variant, each with ITS OWN qty, order_value and commission
            // (verified against the Shopee CSV 03/11/2026: 39/39 multi-line groups
            // match only when summed). Unit price stays last-wins.
            if (count($group['rows']) > 1) {
                $row = $this->mergeLines($group['rows'], $row);
            }

            if ((float) ($row['mcn_management_fee'] ?? 0) > 0) {
                $mcnFeeRows++;
            }

            $row['import_batch'] = $importBatch;
            $row['source_file'] = self::SOURCE_FILE;
            $row['line_index'] = $rowIndex;
            // Nhãn Affiliate ID (chỉ để thống kê, không vào diff / không ảnh hưởng tiền). Ưu tiên tên tài khoản
            // Shopee API ghi trên dòng đơn (một key có thể lấy đơn của nhiều ID); không khớp thì theo nguồn đã lấy đơn.
            $byUsername = $accountsByUsername[mb_strtolower((string) ($row['affiliate_username'] ?? ''))] ?? null;
            $row['affiliate_account_id'] = $byUsername ?? $affiliateAccountId;
            $row['affiliate_account_explicit'] = $byUsername !== null;

            $dbRow = $existing[$key] ?? null;

            if ($dbRow === null) {
                $plan[] = $this->entry(self::ACTION_CREATE, $orderSn, $itemId, $row, null, null, $group);
                $counts[self::ACTION_CREATE]++;

                continue;
            }

            $resolvedUserId = $this->resolveUserId($row['sub_id1'] ?? null);
            // Với mã ẩn: so username trong DB với username THẬT của mã (không phải chính mã).
            $apiUsername = $this->apiUsername($row['sub_id1'] ?? null);
            $userConflict = false;
            if ($dbRow->username !== null
                && ($row['sub_id1'] ?? null) !== null
                && $dbRow->username !== $apiUsername
                && $resolvedUserId !== null
                && $dbRow->user_id !== null
                && $resolvedUserId !== $dbRow->user_id
            ) {
                $userConflict = true;
            }

            if ($userConflict) {
                $plan[] = $this->entry(self::ACTION_USER_CONFLICT, $orderSn, $itemId, $row, $dbRow, null, $group);
                $counts[self::ACTION_USER_CONFLICT]++;
                $userConflicts[] = [
                    'order_id' => $orderSn,
                    'item_id' => $itemId,
                    'db_username' => $dbRow->username,
                    'api_sub_id1' => $row['sub_id1'],
                    'db_user_id' => $dbRow->user_id,
                    'api_user_id' => $resolvedUserId,
                ];

                continue;
            }

            // Info-only: API sub_id1 differs from DB username but does NOT
            // qualify as a conflict (API sub_id1 resolves to nobody, or to the
            // same user). Never blocks, never rewrites the user mapping.
            if ($dbRow->username !== null
                && ($row['sub_id1'] ?? null) !== null
                && $dbRow->username !== $apiUsername
            ) {
                $subIdMismatches[$orderSn.'|'.$itemId] = [
                    'order_id' => $orderSn,
                    'item_id' => $itemId,
                    'db_username' => $dbRow->username,
                    'api_sub_id1' => $row['sub_id1'],
                    'db_user_id' => $dbRow->user_id,
                    'api_user_id' => $resolvedUserId,
                ];
            }

            $protected = $dbRow->isFinalized()
                || $dbRow->locked_at !== null
                || $dbRow->isReversed()
                || isset($creditedIds[$dbRow->id]);

            $changes = $this->diff($dbRow, $row);

            if ($protected) {
                if ($changes === []) {
                    $plan[] = $this->entry(self::ACTION_UNCHANGED, $orderSn, $itemId, $row, $dbRow, null, $group);
                    $counts[self::ACTION_UNCHANGED]++;
                } else {
                    $plan[] = $this->entry(self::ACTION_PROTECTED, $orderSn, $itemId, $row, $dbRow, $changes, $group);
                    $counts[self::ACTION_PROTECTED]++;
                }

                continue;
            }

            // Spec §11: never downgrade a completed row when API says paid/unpaid.
            if ($dbRow->affiliate_status === self::COMPLETED_STATUS
                && $row['affiliate_status'] !== self::COMPLETED_STATUS
                && $changes !== []
            ) {
                $plan[] = $this->entry(self::ACTION_NO_DOWNGRADE, $orderSn, $itemId, $row, $dbRow, $changes, $group);
                $counts[self::ACTION_NO_DOWNGRADE]++;

                continue;
            }

            if ($changes === []) {
                $plan[] = $this->entry(self::ACTION_UNCHANGED, $orderSn, $itemId, $row, $dbRow, null, $group);
                $counts[self::ACTION_UNCHANGED]++;

                continue;
            }

            $plan[] = $this->entry(self::ACTION_UPDATE, $orderSn, $itemId, $row, $dbRow, $changes, $group);
            $counts[self::ACTION_UPDATE]++;
        }

        return [
            'plan' => $plan,
            'overlap_groups' => count($overlapGroups),
            'overlap_orders' => $overlapOrders,
            'counts' => $counts,
            'user_conflicts' => $userConflicts,
            'sub_id_mismatches' => array_values($subIdMismatches),
            'mcn_fee_rows' => $mcnFeeRows,
        ];
    }

    /**
     * Apply only create/update actions. NEVER touches the wallet.
     *
     * @return array{created:int, updated:int}
     */
    public function apply(array $planResult): array
    {
        return DB::transaction(function () use ($planResult) {
            $created = 0;
            $updated = 0;

            $now = Carbon::now();

            foreach ($planResult['plan'] as $entry) {
                if ($entry['action'] === self::ACTION_CREATE) {
                    $row = $entry['row'];

                    AffiliateOrderItem::create(array_filter([
                        'affiliate_account_id' => AffiliateOrderItem::hasAccountColumn() ? ($row['affiliate_account_id'] ?? null) : null,
                    ], static fn ($v) => $v !== null) + [
                        'order_id' => $entry['order_id'],
                        'order_status' => $row['order_status'],
                        'checkout_id' => $row['checkout_id'] ?? '',
                        'ordered_at' => $row['ordered_at'] !== null ? Carbon::parse($row['ordered_at']) : null,
                        'completed_at' => $row['completed_at'] !== null ? Carbon::parse($row['completed_at']) : null,
                        'clicked_at' => $row['clicked_at'] !== null ? Carbon::parse($row['clicked_at']) : null,
                        // Shop/model columns are NOT NULL but the AddLiveTag
                        // conversions payload carries no shop data — mirror the
                        // TikTok sync convention (empty/0 defaults).
                        'shop_name' => '',
                        'shop_id' => 0,
                        'item_id' => $entry['item_id'],
                        'item_name' => $row['item_name'] ?? '',
                        'model_id' => 0,
                        'item_price' => $row['item_price'],
                        'quantity' => $row['quantity'],
                        'order_amount' => $row['order_amount'],
                        'refund_amount' => 0,
                        'commission_type' => '',
                        'shopee_commission_rate' => $this->parseRate($row['shopee_commission_rate'] ?? $row['commission_rate'] ?? null) ?? 0,
                        'shopee_commission' => 0,
                        'seller_commission_rate' => $this->parseRate($row['seller_commission_rate'] ?? $row['shop_commission_rate'] ?? $row['xtra_commission_rate'] ?? null) ?? 0,
                        'xtra_commission' => 0,
                        'total_product_commission' => $row['total_product_commission'],
                        'order_commission_shopee' => 0,
                        'order_commission_seller' => 0,
                        'total_order_commission' => $row['total_product_commission'],
                        'mcn_management_fee' => $row['mcn_management_fee'],
                        'agreed_commission_rate' => 0,
                        'net_commission' => $row['total_product_commission'],
                        'affiliate_status' => $row['affiliate_status'],
                        'commission_status' => $row['commission_status'] ?? null,
                        'sub_id1' => $row['sub_id1'],
                        'sub_id2' => $row['sub_id2'],
                        'sub_id3' => $row['sub_id3'],
                        'sub_id4' => $row['sub_id4'],
                        'sub_id5' => $row['sub_id5'],
                        'platform' => 'Shopee',
                        'user_id' => $this->resolveUserId($row['sub_id1'] ?? null),
                        'username' => $this->apiUsername($row['sub_id1'] ?? null),
                        'cashback_rate' => $row['cashback_rate'],
                        'cashback_amount' => $row['cashback_amount'],
                        'import_batch' => $row['import_batch'],
                        'source_file' => $row['source_file'],
                        'first_imported_at' => $now,
                        'last_shopee_sync_at' => $now,
                    ]);
                    $created++;

                    continue;
                }

                if ($entry['action'] !== self::ACTION_UPDATE) {
                    continue;
                }

                $dbRow = $entry['db_row'];
                $row = $entry['row'];
                $changes = $entry['changes'];

                $payload = ['last_shopee_sync_at' => $now];
                foreach (array_keys($changes) as $field) {
                    $payload[$field] = $row[$field];
                }
                // Create path mirrors product commission into these; keep them in step.
                if (array_key_exists('total_product_commission', $payload)) {
                    $payload['total_order_commission'] = $payload['total_product_commission'];
                    $payload['net_commission'] = $payload['total_product_commission'];
                }
                // Refresh batch/source markers on every touch.
                $payload['import_batch'] = $row['import_batch'];
                $payload['source_file'] = $row['source_file'];

                // Re-read to re-apply lifecycle guards at write time.
                $fresh = AffiliateOrderItem::query()
                    ->where('id', $dbRow->id)
                    ->lockForUpdate()
                    ->first();

                if ($fresh === null
                    || $fresh->isFinalized()
                    || $fresh->locked_at !== null
                    || $fresh->isReversed()
                    || $fresh->hasCompletedCashbackCredit()
                ) {
                    continue;
                }

                if ($fresh->affiliate_status === self::COMPLETED_STATUS
                    && ($payload['affiliate_status'] ?? $fresh->affiliate_status) !== self::COMPLETED_STATUS
                ) {
                    unset($payload['affiliate_status']);
                }

                $fresh->fill($payload);
                $fresh->save();
                $updated++;
            }

            $this->syncCommissionStatus($planResult['plan']);

            return ['created' => $created, 'updated' => $updated];
        });
    }

    /**
     * commission_status chỉ để hiển thị (tách "hủy đơn" và "hoa hồng không hợp lệ"), không
     * ảnh hưởng tiền → ghi riêng cho MỌI dòng đã có, kể cả dòng protected, và không tính vào
     * diff/updated để dòng đã cộng ví không bị đếm "protected" mãi mãi. Không đụng updated_at.
     */
    private function syncCommissionStatus(array $plan): void
    {
        $this->stampAffiliateAccount($plan);

        foreach ($plan as $entry) {
            $dbRow = $entry['db_row'] ?? null;
            $new = $entry['row']['commission_status'] ?? null;
            if ($dbRow === null
                || $new === null
                || $entry['action'] === self::ACTION_USER_CONFLICT
                || (string) $dbRow->commission_status === (string) $new
            ) {
                continue;
            }

            DB::table('affiliate_order_items')->where('id', $dbRow->id)->update(['commission_status' => $new]);
        }
    }

    /**
     * Gắn nhãn Affiliate ID cho dòng ĐÃ CÓ. Chỉ là nhãn thống kê nên áp cho cả dòng protected / đã cộng
     * ví và không đụng `updated_at`.
     * - Nhãn theo nguồn lấy đơn: chỉ điền dòng chưa có nhãn (đơn cũ trước khi chia ID), không ghi đè.
     * - Nhãn theo tên tài khoản Shopee API ghi trên dòng (explicit): sửa cả nhãn sai đã có
     *   (VD: đơn của ID phụ lấy bằng key hệ thống trước đây bị gắn ID chính).
     */
    private function stampAffiliateAccount(array $plan): void
    {
        if (! AffiliateOrderItem::hasAccountColumn()) {
            return;
        }

        foreach ($plan as $entry) {
            $dbRow = $entry['db_row'] ?? null;
            $accountId = $entry['row']['affiliate_account_id'] ?? null;
            $explicit = (bool) ($entry['row']['affiliate_account_explicit'] ?? false);

            if ($dbRow === null
                || $accountId === null
                || (int) $dbRow->affiliate_account_id === (int) $accountId
                || (! $explicit && $dbRow->affiliate_account_id !== null)
                || $entry['action'] === self::ACTION_USER_CONFLICT
            ) {
                continue;
            }

            DB::table('affiliate_order_items')
                ->where('id', $dbRow->id)
                ->when(! $explicit, fn ($q) => $q->whereNull('affiliate_account_id'))
                ->update(['affiliate_account_id' => $accountId]);
        }
    }

    /**
     * Dòng API báo hoa hồng không hợp lệ (đơn vẫn giao) mà DB chưa ghi nhận — dùng để cảnh báo
     * admin. Gồm cả dòng protected (đã cộng ví): trường hợp này admin càng cần biết.
     *
     * @return list<array{order_id:string,item_id:string,item_name:?string,username:?string,order_amount:float,cashback_amount:float,ordered_at:?string,credited:bool}>
     */
    public function newlyCommissionInvalid(array $planResult): array
    {
        $out = [];
        foreach ($planResult['plan'] as $entry) {
            $row = $entry['row'];
            if (! AffiliateOrderItem::commissionInvalid($row['affiliate_status'] ?? null, $row['commission_status'] ?? null)) {
                continue;
            }
            $dbRow = $entry['db_row'] ?? null;
            if ($dbRow !== null && $dbRow->isCommissionInvalid()) {
                continue;
            }
            $out[] = [
                'order_id' => $entry['order_id'],
                'item_id' => $entry['item_id'],
                'item_name' => $row['item_name'] ?? null,
                'username' => $dbRow?->username ?? $this->apiUsername($row['sub_id1'] ?? null),
                'order_amount' => (float) ($row['order_amount'] ?? 0),
                'cashback_amount' => (float) ($dbRow?->cashback_amount ?? 0),
                'ordered_at' => $row['ordered_at'] ?? null,
                'credited' => $dbRow !== null && $dbRow->hasCompletedCashbackCredit(),
            ];
        }

        return $out;
    }

    /**
     * PHASE 2: credit cashback for eligible plan entries. MUST be called after
     * apply() so freshly created rows exist. Idempotent — rows that already have
     * a completed cashback credit are skipped.
     *
     * @return array<string,int>
     */
    public function credit(array $planResult, WalletService $wallet): array
    {
        $counts = [
            'checked' => 0,
            'credited' => 0,
            'already_credited' => 0,
            'protected' => 0,
            'user_conflict' => 0,
            'not_completed' => 0,
            'zero_cashback' => 0,
            'no_user' => 0,
            'missing' => 0,
            'errors' => 0,
        ];

        $keys = [];
        foreach ($planResult['plan'] as $entry) {
            if ($entry['action'] === self::ACTION_PROTECTED) {
                $counts['protected']++;

                continue;
            }
            if ($entry['action'] === self::ACTION_USER_CONFLICT) {
                $counts['user_conflict']++;

                continue;
            }
            $keys[] = $entry['order_id'].'|'.$entry['item_id'];
        }
        $keys = array_values(array_unique($keys));

        if ($keys === []) {
            return $counts;
        }

        $rows = $this->loadExisting($keys);

        foreach ($keys as $key) {
            $item = $rows[$key] ?? null;
            if ($item === null) {
                $counts['missing']++;

                continue;
            }
            $counts['checked']++;

            if ($item->isFinalized() || $item->locked_at !== null || $item->isReversed()) {
                $counts['protected']++;

                continue;
            }
            if ($item->affiliate_status !== self::COMPLETED_STATUS) {
                $counts['not_completed']++;

                continue;
            }
            if ((float) $item->cashback_amount <= 0) {
                $counts['zero_cashback']++;

                continue;
            }
            if ($item->user_id === null) {
                $counts['no_user']++;

                continue;
            }
            if ($item->hasCompletedCashbackCredit()) {
                $counts['already_credited']++;

                continue;
            }

            try {
                $transaction = $wallet->creditCashback($item, throwOnDuplicate: false);
            } catch (\Throwable $e) {
                $counts['errors']++;
                Log::warning('[ConversionsImporter] cashback credit failed', [
                    'key' => $key,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if ($transaction !== null) {
                $counts['credited']++;
            } else {
                $counts['already_credited']++;
            }
        }

        return $counts;
    }

    /**
     * @param  list<string>  $keys  "orderSn|itemId"
     * @return array<string, AffiliateOrderItem>
     */
    private function loadExisting(array $keys): array
    {
        $orderIds = [];
        foreach ($keys as $key) {
            $orderIds[] = explode('|', $key, 2)[0];
        }
        $orderIds = array_values(array_unique($orderIds));

        $map = [];
        AffiliateOrderItem::query()
            ->where('platform', 'Shopee')
            ->whereIn('order_id', $orderIds)
            ->orderBy('id')
            ->get()
            ->each(function (AffiliateOrderItem $row) use (&$map) {
                $map[$row->order_id.'|'.$row->item_id] = $row;
            });

        return $map;
    }

    /**
     * Batch-load affiliate_order_item ids that already have a COMPLETED cashback
     * credit (money already moved) so plan() avoids one query per row.
     *
     * @param  array<string, AffiliateOrderItem>  $existing
     * @return array<int, true>
     */
    private function loadCreditedIds(array $existing): array
    {
        if ($existing === []) {
            return [];
        }

        $ids = array_map(static fn (AffiliateOrderItem $row): int => $row->id, array_values($existing));

        $credited = [];
        WalletTransaction::query()
            ->where('reference_type', 'affiliate_order_item')
            ->whereIn('reference_id', $ids)
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->pluck('reference_id')
            ->each(function ($id) use (&$credited) {
                $credited[(int) $id] = true;
            });

        return $credited;
    }

    /**
     * Sum quantity, order value, commission and MCN fee over all API lines
     * (variants) of one order|item group and recompute cashback from the sums.
     *
     * @param  list<array>  $lines
     */
    private function mergeLines(array $lines, array $row): array
    {
        $quantity = 0;
        $orderAmount = 0.0;
        $itemAmount = 0.0;
        $commission = 0.0;
        $mcnFee = 0.0;
        foreach ($lines as $line) {
            $quantity += (int) ($line['quantity'] ?? 0);
            $orderAmount += (float) ($line['order_amount'] ?? 0);
            $itemAmount += (float) ($line['item_price'] ?? 0) * (int) ($line['quantity'] ?? 0);
            $commission += (float) ($line['total_product_commission'] ?? 0);
            $mcnFee += (float) ($line['mcn_management_fee'] ?? 0);
        }

        $cb = $this->parser->calculateCashback($commission, $itemAmount);

        $row['quantity'] = $quantity;
        $row['order_amount'] = $orderAmount;
        $row['total_product_commission'] = $commission;
        $row['mcn_management_fee'] = $mcnFee;
        $row['mcn_fee'] = $mcnFee;
        $row['cashback_rate'] = $cb['rate'];
        $row['cashback_amount'] = $cb['amount'];

        return $row;
    }

    private function resolveUserId(?string $subId1): ?int
    {
        $subId1 = $subId1 !== null ? trim($subId1) : null;
        if ($subId1 === null || $subId1 === '') {
            return null;
        }

        return app(AffiliateSubId::class)->resolveUser($subId1)?->id;
    }

    /**
     * Username để ghi/so sánh cho một sub_id1: nếu sub_id1 là mã ẩn thì là username thật của chủ mã;
     * ngược lại giữ nguyên sub_id1 (hành vi cũ, kể cả khi không khớp user nào).
     */
    private function apiUsername(?string $subId1): ?string
    {
        $subIds = app(AffiliateSubId::class);
        if ($subId1 === null || ! $subIds->looksLikeCode(trim($subId1))) {
            return $subId1;
        }

        $resolved = $subIds->resolve($subId1);

        return ($resolved !== null && $resolved['via'] === 'code') ? $resolved['user']->username : $subId1;
    }

    /**
     * Fields the API sync is allowed to change on an ordinary row.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function diff(AffiliateOrderItem $dbRow, array $row): array
    {
        $changes = [];

        $stringFields = ['affiliate_status', 'order_status', 'checkout_id', 'item_name'];
        foreach ($stringFields as $field) {
            $old = $dbRow->{$field};
            $new = $row[$field] ?? null;
            if ($new !== null && (string) $old !== (string) $new) {
                $changes[$field] = [$old, $new];
            }
        }

        $numericFields = ['item_price', 'quantity', 'order_amount', 'total_product_commission', 'cashback_rate', 'cashback_amount', 'mcn_management_fee'];
        foreach ($numericFields as $field) {
            $old = (float) ($dbRow->{$field} ?? 0);
            $new = (float) ($row[$field] ?? 0);
            if (abs($old - $new) > 0.009) {
                $changes[$field] = [$old, $new];
            }
        }

        $dateFields = ['ordered_at', 'completed_at', 'clicked_at'];
        foreach ($dateFields as $field) {
            $old = $dbRow->{$field} !== null ? $dbRow->{$field}->format('Y-m-d H:i:s') : null;
            $new = $row[$field] ?? null;
            if ($old !== $new) {
                $changes[$field] = [$old, $new];
            }
        }

        return $changes;
    }

    private function parseRate($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            $r = (float) $v;
            if ($r > 1) {
                $r = $r / 100;
            }
            if ($r < 0) {
                return null;
            }
            return $r;
        }
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        $s = str_replace('%', '', $s);
        $s = str_replace(',', '.', $s);
        if (is_numeric($s)) {
            $r = (float) $s;
            if ($r > 1) {
                $r = $r / 100;
            }
            if ($r < 0) {
                return null;
            }
            return $r;
        }
        return null;
    }

    private function entry(
        string $action,
        string $orderSn,
        string $itemId,
        array $row,
        ?AffiliateOrderItem $dbRow,
        ?array $changes,
        array $group
    ): array {
        return [
            'action' => $action,
            'order_id' => $orderSn,
            'item_id' => $itemId,
            'row' => $row,
            'db_row' => $dbRow,
            'changes' => $changes,
            'overlap_lines' => count($group['rows']),
        ];
    }
}
