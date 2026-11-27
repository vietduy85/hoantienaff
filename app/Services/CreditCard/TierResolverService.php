<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\PolicyTierCategoryTransactionCap;
use App\Models\CreditCard\PolicyVersion;
use App\Models\CreditCard\UserCard;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * TierResolverService — tra cứu từ dữ liệu ĐÃ RESOLVE, không tự tính.
 *
 * Nhận `totalEligibleSpend` làm input rồi trả về bậc khớp. Việc cộng tổng chi
 * tiêu thuộc về `CashbackRecordService` (tầng DB); tầng này chỉ tra bảng.
 *
 * Tier là RETROACTIVE: bậc phụ thuộc TỔNG của cả kỳ, không phụ thuộc tiến trình
 * từng giao dịch. Khoảng là nửa mở [min_total_spend, max_total_spend).
 */
class TierResolverService
{
    /**
     * Bậc chứa `total` (nửa mở). Trả null nếu không có bậc nào phủ `total`.
     *
     * Nếu dữ liệu cấu hình chồng nhau, chọn bậc hẹp nhất rồi theo id để TẤT ĐỊNH.
     */
    public function resolveTier(PolicyVersion $policyVersion, float $total): ?PolicyTier
    {
        return $this->resolveTierFromTiers($this->tiersOfVersion($policyVersion), $total);
    }

    /**
     * Bậc chứa `total` trong MỘT tập bậc đã load sẵn.
     *
     * ---------------------------------------------------------------------------
     * VÌ SAO TÁCH RIÊNG
     * ---------------------------------------------------------------------------
     * Khi cần tra nhiều thẻ cùng lúc (quota từng thẻ), gọi `resolveTier()` cho
     * từng thẻ sẽ bắn một query `PolicyTier` mỗi thẻ — N+1. Hàm này nhận tập bậc
     * đã gom sẵn nên người gọi chỉ cần MỘT query cho tất cả thẻ.
     *
     * Toàn bộ quy tắc khoảng (`contains`) và cách chọn khi cấu hình chồng nhau
     * (`width` + `id`) vẫn nằm trong class này, và `resolveTier()` gọi lại chính
     * nó — nên chỉ có MỘT cách hiểu "bậc nào chứa tổng này" trong toàn module,
     * không có bản sao nào ở nơi khác.
     *
     * @param  Collection<int, PolicyTier>  $tiers
     */
    public function resolveTierFromTiers(Collection $tiers, float $total): ?PolicyTier
    {
        return $tiers
            ->filter(fn (PolicyTier $tier): bool => $this->contains($tier, $total))
            ->sortBy(fn (PolicyTier $tier): array => [
                $this->width($tier),
                $tier->id,
            ])
            ->values()
            ->first();
    }

    /**
     * Toàn bộ bậc của một policy version.
     *
     * Cho phép gom bậc của NHIỀU version trong MỘT query rồi đưa vào
     * {@see resolveTierFromTiers()}.
     *
     * @return Collection<int, PolicyTier>
     */
    public function tiersOfVersion(PolicyVersion $policyVersion): Collection
    {
        if (TierReadCache::active()) {
            return TierReadCache::tiersOf((int) $policyVersion->id);
        }

        return PolicyTier::query()
            ->where('policy_id', $policyVersion->id)
            ->get();
    }

    /**
     * Toàn bộ rule cashback của một bậc, đã hydrate thành mảng phẳng cho
     * `CashbackCalculator`.
     *
     * CHỈ lấy rule `is_enabled = 1`.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * {@see rulesForTier()} cho NHIỀU bậc trong một truy vấn (màn chỉ đọc như Tổng quan
     * gọi theo từng thẻ). Thứ tự rule trong từng bậc giữ đúng (sort_order, id).
     *
     * @param  array<int, int>  $tierIds
     * @return array<int, array<int, array<string, mixed>>> tier_id ⇒ rules
     */
    public function rulesForTiers(array $tierIds): array
    {
        $tierIds = array_values(array_unique(array_map('intval', $tierIds)));

        if ($tierIds === []) {
            return [];
        }

        $grouped = PolicyTierCategory::query()
            ->whereIn('tier_id', $tierIds)
            ->where('is_enabled', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('tier_id');

        $result = [];
        foreach ($tierIds as $tierId) {
            $result[$tierId] = $this->hydrate($grouped->get($tierId) ?? collect());
        }

        return $result;
    }

    /**
     * {@see transactionCapsForTier()} cho NHIỀU bậc trong một truy vấn.
     *
     * @param  array<int, int>  $tierIds
     * @return array<int, array<int, array<string, mixed>>> tier_id ⇒ caps
     */
    public function transactionCapsForTiers(array $tierIds): array
    {
        $tierIds = array_values(array_unique(array_map('intval', $tierIds)));

        if ($tierIds === []) {
            return [];
        }

        $grouped = PolicyTierCategoryTransactionCap::query()
            ->whereIn('policy_tier_id', $tierIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('policy_tier_id');

        $result = [];
        foreach ($tierIds as $tierId) {
            $result[$tierId] = $this->mapCaps($grouped->get($tierId) ?? collect());
        }

        return $result;
    }

    public function rulesForTier(?PolicyTier $tier): array
    {
        if ($tier === null) {
            return [];
        }

        $rules = TierReadCache::active()
            ? TierReadCache::rulesOf((int) $tier->id)
            : PolicyTierCategory::query()
                ->where('tier_id', $tier->id)
                ->where('is_enabled', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

        return $this->hydrate($rules);
    }

    /**
     * {@see rulesForTier()} cộng thêm các rule ĐANG TẮT có id trong `$includeIds` — dùng để thử một
     * danh mục tự chọn khác mặc định (gợi ý thẻ thị trường). Không đụng cache, không ghi DB.
     *
     * @param  array<int, int>  $includeIds
     * @return array<int, array<string, mixed>>
     */
    public function rulesForTierIncluding(PolicyTier $tier, array $includeIds): array
    {
        if ($includeIds === []) {
            return $this->rulesForTier($tier);
        }

        return $this->hydrate(PolicyTierCategory::query()
            ->where('tier_id', $tier->id)
            ->where(fn ($q) => $q->where('is_enabled', true)->orWhereIn('id', $includeIds))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get());
    }

    /**
     * Các điều kiện cap động của một bậc — áp cho MỌI rule trong bậc.
     *
     * @return array<int, array<string, mixed>>
     */
    public function transactionCapsForTier(?PolicyTier $tier): array
    {
        if ($tier === null) {
            return [];
        }

        return $this->mapCaps(TierReadCache::active()
            ? TierReadCache::capsOf((int) $tier->id)
            : PolicyTierCategoryTransactionCap::query()
                ->where('policy_tier_id', $tier->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get());
    }

    /**
     * @param  Collection<int, PolicyTierCategoryTransactionCap>  $caps
     * @return array<int, array<string, mixed>>
     */
    private function mapCaps(Collection $caps): array
    {
        return $caps
            ->map(fn (PolicyTierCategoryTransactionCap $cap): array => [
                'min_transaction_amount' => (float) $cap->min_transaction_amount,
                'max_transaction_amount' => $cap->max_transaction_amount === null
                    ? null
                    : (float) $cap->max_transaction_amount,
                'max_cashback_per_transaction' => (float) $cap->max_cashback_per_transaction,
            ])
            ->all();
    }

    /**
     * Toàn bộ rule cashback của MỌI bậc trong một version.
     *
     * Dùng để xác định "giao dịch nào đủ điều kiện về mặt rule" — phải KHÔNG
     * phụ thuộc bậc, vì bậc là kết quả của tổng chi tiêu (retroactive). Nếu lấy
     * rule theo bậc trước rồi mới cộng tổng thì thành vòng lặp: tổng phụ thuộc
     * bậc, bậc phụ thuộc tổng.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allEnabledRulesFor(PolicyVersion $policyVersion): array
    {
        if (TierReadCache::active()) {
            $tierIds = TierReadCache::tiersOf((int) $policyVersion->id)->pluck('id');

            return $tierIds->isEmpty() ? [] : $this->hydrate(TierReadCache::rulesOfTiers($tierIds));
        }

        $tierIds = PolicyTier::query()
            ->where('policy_id', $policyVersion->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('id');

        if ($tierIds->isEmpty()) {
            return [];
        }

        $rules = PolicyTierCategory::query()
            ->whereIn('tier_id', $tierIds)
            ->where('is_enabled', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $this->hydrate($rules);
    }

    /**
     * Chuyển collection rule thành mảng phẳng cho `CashbackCalculator`.
     *
     * ---------------------------------------------------------------------------
     * `combo_category_ids` — VÌ SAO PHẢI HYDRATE SẴN
     * ---------------------------------------------------------------------------
     * Rule combo khớp giao dịch theo membership, nên engine cần biết TRƯỚC danh
     * sách danh mục thành viên. Nếu để `CashbackCalculator` tự truy vấn, mỗi lần
     * gọi sẽ bắn thêm N query trong vòng lặp giao dịch.
     *
     * Gom TẤT CẢ membership của các combo trong truy vấn này bằng MỘT lần query
     * (`whereIn(combo_id)`), rồi đính vào từng rule. Một policy chỉ có vài chục
     * rule nên chi phí không đáng kể, và đảm bảo engine thuần túy: không query DB.
     *
     * Rule không phải combo ⇒ `combo_category_ids = []` (KHÔNG phải null) để
     * `CashbackCalculator` không phải null-check ở mọi chỗ.
     *
     * @param  Collection<int, PolicyTierCategory>  $rules
     * @return array<int, array<string, mixed>>
     */
    private function hydrate(Collection $rules): array
    {
        $comboIds = $rules
            ->pluck('combo_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $membersByCombo = $comboIds->isEmpty()
            ? collect()
            : (TierReadCache::active()
                ? $comboIds->mapWithKeys(fn (int $id): array => [$id => TierReadCache::comboMembers($id)])
                    ->filter(fn (array $members): bool => $members !== [])
                : CategoryComboItem::query()
                    ->whereIn('combo_id', $comboIds->all())
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['combo_id', 'category_id'])
                    ->groupBy('combo_id')
                    ->map(fn (Collection $items): array => $items
                        ->map(fn (CategoryComboItem $item): int => (int) $item->category_id)
                        ->all()));

        return $rules
            ->map(fn (PolicyTierCategory $rule): array => [
                'id' => $rule->id,
                'category_id' => $rule->category_id,
                'combo_id' => $rule->combo_id,
                'combo_category_ids' => $rule->combo_id === null
                    ? []
                    : $membersByCombo->get((int) $rule->combo_id, []),
                'scope_type' => $rule->scope_type ?? PolicyTierCategory::SCOPE_CATEGORY,
                'counts_toward_tier_cap' => (bool) ($rule->counts_toward_tier_cap ?? true),
                'spend_from' => (float) $rule->spend_from,
                'spend_to' => $rule->spend_to === null ? null : (float) $rule->spend_to,
                'cashback_percent' => (float) $rule->cashback_percent,
                'max_cashback_per_transaction' => $rule->max_cashback_per_transaction === null
                    ? null
                    : (float) $rule->max_cashback_per_transaction,
                'max_cashback_per_category_per_period' => $rule->max_cashback_per_category_per_period === null
                    ? null
                    : (float) $rule->max_cashback_per_category_per_period,
                'min_transaction_amount' => $rule->min_transaction_amount === null
                    ? null
                    : (float) $rule->min_transaction_amount,
            ])
            ->all();
    }

    /**
     * Policy version hiện hành cho thẻ tại một ngày bất kỳ.
     *
     * Quy tắc:
     *   1. Ưu tiên chuỗi version có `current_policy_id` trên thẻ (nếu còn hiệu lực).
     *   2. Nếu không, lấy version hiệu lực mới nhất theo `effective_from`.
     *
     * User KHÔNG chọn version — hệ thống tự resolve.
     *
     * ---------------------------------------------------------------------------
     * `$strictCurrentPolicy` — KHÔNG đoán bừa policy
     * ---------------------------------------------------------------------------
     * Bước 2 là một câu hỏi mơ hồ: "version hiệu lực mới nhất của thẻ" là version
     * nào khi thẻ có NHIỀU policy cùng `status = active`? Không có câu trả lời duy
     * nhất, nên bước này chỉ đúng khi thẻ thật sự CHƯA có `current_policy_id`.
     *
     * Đó chính là lỗ đã làm Tổng quan hiện sai bậc đích: một model `UserCard` nạp
     * bằng `select()` giới hạn cột sẽ KHÔNG có `current_policy_id`, bước 1 bị bỏ
     * qua, và bước 2 trả về một policy CŨ của thẻ — bậc của nó không có rule
     * quota nào được tick ⇒ quota biến mất ở mọi thẻ chưa có kỳ sao kê.
     *
     *   - `false` (mặc định): giữ nguyên hành vi cũ. Dùng cho ENGINE
     *     (`PolicyEngineService`), vì engine cố ý tra theo ngày hiệu lực để tính
     *     đúng kỳ lịch sử và để trả `null` ⇒ `no_policy_version` khi thẻ chưa có
     *     policy nào hiệu lực. Đổi bước 2 ở đây là đổi nghiệp vụ cashback.
     *   - `true`: chỉ dùng đúng chuỗi `current_policy_id`; không có version hiệu
     *     lực thì lấy version MỚI NHẤT của chính chuỗi đó, và không hề rơi sang
     *     policy khác. Cột `current_policy_id` chưa được nạp thì trả `null` thay
     *     vì bịa ra một policy. Dùng cho đường ĐỌC của quota.
     */
    public function resolvePolicyVersion(
        UserCard $userCard,
        DateTimeInterface $date,
        bool $strictCurrentPolicy = false,
    ): ?PolicyVersion {
        // `getAttribute()` trả null cho cả hai trường hợp "cột có nhưng NULL" và
        // "cột KHÔNG được nạp", nên phải hỏi thẳng mảng thuộc tính.
        $hasCurrentPolicyColumn = array_key_exists('current_policy_id', $userCard->getAttributes());
        $currentPolicyId = $userCard->getAttribute('current_policy_id');

        if ($currentPolicyId === null && $strictCurrentPolicy && ! $hasCurrentPolicyColumn) {
            // Không xác định được policy hiện tại của thẻ. Trả null để lỗi lộ ra
            // ở test thay vì hiện ra một bậc/quota hoàn toàn không liên quan.
            return null;
        }

        $current = $userCard->currentPolicy;

        if ($current !== null) {
            $chain = $current->isRoot() ? $current : $current->root;

            $ownerCardId = $chain !== null ? (int) $chain->user_card_id : (int) $userCard->id;

            if ($ownerCardId === (int) $userCard->id) {
                $version = $this->versionInChainEffectiveOn($chain, $date);

                if ($version !== null) {
                    return $version;
                }

                // Có `current_policy_id` nhưng chưa có version nào hiệu lực vào
                // `$date`. Ở chế độ strict thì lấy version mới nhất của chính chuỗi
                // này — thẻ vẫn dùng policy của nó, chỉ là chưa tới ngày hiệu lực.
                if ($strictCurrentPolicy) {
                    return $this->latestVersionInChain($chain);
                }
            }
        }

        $effective = PolicyVersion::query()
            ->where('user_card_id', $userCard->id)
            ->whereIn('status', [Policy::STATUS_ACTIVE, Policy::STATUS_SUPERSEDED])
            ->whereDate('effective_from', '<=', $date)
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $date);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('version_no')
            ->first();

        return $effective ?? $this->earliestVersionCovering($userCard, $date);
    }

    /**
     * Chính sách ĐẦU TIÊN của thẻ áp ngược cho mọi ngày TRƯỚC nó (user chốt 26/11/2026):
     * chính sách không phụ thuộc ngày tạo thẻ / kỳ sao kê đã chọn — tạo thẻ hôm nay rồi
     * nhập giao dịch của các kỳ trước vẫn được tính theo chính sách đầu tiên.
     *
     * "Đầu tiên" = `effective_from` nhỏ nhất trong các version CÒN khoảng hiệu lực
     * (`effective_to` null hoặc ≥ `effective_from`; version bị thay thế toàn bộ có
     * khoảng rỗng nên bị bỏ); trùng ngày ⇒ bản ghi sau cùng. Chỉ áp khi `$date` đứng
     * TRƯỚC bản đó — không lấp khoảng trống giữa các version.
     */
    private function earliestVersionCovering(UserCard $userCard, DateTimeInterface $date): ?PolicyVersion
    {
        $earliest = PolicyVersion::query()
            ->where('user_card_id', $userCard->id)
            ->whereIn('status', [Policy::STATUS_ACTIVE, Policy::STATUS_SUPERSEDED])
            ->where(function ($query): void {
                $query->whereNull('effective_to')
                    ->orWhereColumn('effective_to', '>=', 'effective_from');
            })
            ->orderBy('effective_from')
            ->orderByDesc('id')
            ->first();

        if ($earliest === null || $earliest->effective_from === null) {
            return null;
        }

        return CarbonImmutable::instance($date)->startOfDay()->lt(CarbonImmutable::instance($earliest->effective_from)->startOfDay())
            ? $earliest
            : null;
    }

    /**
     * Version đang hiệu lực trong chuỗi version `root` tại `$date`.
     */
    public function versionInChainEffectiveOn(Policy $root, DateTimeInterface $date): ?PolicyVersion
    {
        $rootId = $root->id;

        return PolicyVersion::query()
            ->where(function ($query) use ($rootId): void {
                // Bản ghi root có thể chưa tự trỏ về chính nó (nếu tạo bởi code cũ).
                $query->where('id', $rootId)
                    ->orWhere('root_policy_id', $rootId);
            })
            ->whereIn('status', [Policy::STATUS_ACTIVE, Policy::STATUS_SUPERSEDED])
            ->whereDate('effective_from', '<=', $date)
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $date);
            })
            ->orderByDesc('version_no')
            ->first();
    }

    /**
     * Version MỚI NHẤT trong chuỗi `root`, không xét ngày hiệu lực.
     *
     * Dùng khi `current_policy_id` đã có nhưng chuỗi đó chưa tới ngày hiệu lực:
     * thẻ vẫn thuộc chuỗi này, nên phải đọc chuỗi này chứ không được nhảy sang một
     * policy khác của thẻ.
     */
    private function latestVersionInChain(Policy $root): ?PolicyVersion
    {
        $rootId = $root->id;

        return PolicyVersion::query()
            ->where(function ($query) use ($rootId): void {
                $query->where('id', $rootId)
                    ->orWhere('root_policy_id', $rootId);
            })
            ->whereIn('status', [Policy::STATUS_ACTIVE, Policy::STATUS_SUPERSEDED])
            ->orderByDesc('version_no')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Các version trong một chuỗi, sắp xếp tăng dần version_no.
     *
     * @return Collection<int, PolicyVersion>
     */
    public function chainOf(Policy $root): Collection
    {
        $rootId = $root->id;

        return PolicyVersion::query()
            ->where('id', $rootId)
            ->orWhere('root_policy_id', $rootId)
            ->orderBy('version_no')
            ->get();
    }

    private function contains(PolicyTier $tier, float $total): bool
    {
        if ($total < (float) $tier->min_total_spend) {
            return false;
        }

        if ($tier->max_total_spend !== null && $total >= (float) $tier->max_total_spend) {
            return false;
        }

        return true;
    }

    private function width(PolicyTier $tier): float
    {
        if ($tier->max_total_spend === null) {
            return PHP_FLOAT_MAX;
        }

        return (float) $tier->max_total_spend - (float) $tier->min_total_spend;
    }
}
