<?php

namespace App\Console\Commands;

use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CardPolicyTemplateMatch;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\MccCategoryResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bật "Ánh xạ MCC → danh mục" cho thẻ theo TỪNG USER (quyết định 19/11/2026):
 *
 *   - Áp cho MỌI thẻ của User có chính sách xuất phát từ mẫu hệ thống có bảng ánh xạ, kể cả
 *     thẻ User đã chỉnh chính sách (`mcc_mapping_enabled = 1`).
 *   - User chưa từng nhập giao dịch có MCC ⇒ áp luôn (không có gì để đổi).
 *   - User đã nhập giao dịch có MCC ⇒ chạy thử trong savepoint: chuyển giao dịch cũ có MCC
 *     (kỳ chưa chốt) sang quy tắc mới, tính lại kỳ, so tiền + cảnh báo trước/sau.
 *     Không đổi gì ⇒ áp; có đổi ⇒ hoàn tác riêng User đó, ghi báo cáo chờ Admin quyết.
 *
 * Mặc định CHẠY THỬ (rollback toàn bộ); `--write` mới lưu.
 *
 *   php artisan credit-card:mcc-mapping-rollout
 *   php artisan credit-card:mcc-mapping-rollout --write
 */
class CreditCardMccMappingRollout extends Command
{
    protected $signature = 'credit-card:mcc-mapping-rollout
        {--write : Lưu (mặc định chạy thử rồi hoàn tác)}
        {--user=* : Chỉ xử lý các User có tên này (lặp lại được)}
        {--accept-warnings : Vẫn áp khi thay đổi CHỈ là cảnh báo MCC (tiền + danh mục giữ nguyên)}
        {--accept-changes : Vẫn áp dù đổi tiền/danh mục (Admin đã duyệt từng User — dùng kèm --user)}
        {--skip-old : Chỉ bật ánh xạ cho giao dịch MỚI; giao dịch cũ giữ nguyên cách tính cũ}';

    protected $description = 'Bật ánh xạ MCC → danh mục cho thẻ theo từng User; User nào bị đổi tiền/cảnh báo thì giữ nguyên và báo cáo';

    public function handle(CardPolicyTemplateMatch $match, MccCategoryResolver $resolver, CashbackRecordService $records): int
    {
        $write = (bool) $this->option('write');
        $acceptWarnings = (bool) $this->option('accept-warnings');
        $acceptChanges = (bool) $this->option('accept-changes');
        $skipOld = (bool) $this->option('skip-old');
        $db = DB::connection('creditcard');

        if (($acceptChanges || $skipOld) && $this->option('user') === []) {
            $this->error('--accept-changes / --skip-old phải dùng kèm --user (quyết định theo từng User).');

            return self::FAILURE;
        }

        $cards = UserCard::query()->with('currentPolicy')->get();

        $onlyNames = array_values(array_filter((array) $this->option('user'), fn ($n): bool => trim((string) $n) !== ''));
        if ($onlyNames !== []) {
            $ids = User::query()->whereIn('name', $onlyNames)->pluck('id');
            $missing = array_diff($onlyNames, User::query()->whereIn('id', $ids)->pluck('name')->all());
            if ($missing !== []) {
                $this->error('Không tìm thấy User: '.implode(', ', $missing));

                return self::FAILURE;
            }
            $cards = $cards->whereIn('user_id', $ids->all())->values();
        }

        $names = User::query()->whereIn('id', $cards->pluck('user_id')->unique())->pluck('name', 'id');
        $who = fn (int $userId): string => (string) ($names[$userId] ?? ('(user đã xoá '.$userId.')'));

        $results = [];   // user => ['status', 'cards', 'skipped_cards', 'details']

        $db->beginTransaction();

        try {
            foreach ($cards->groupBy('user_id') as $userId => $userCards) {
                $eligible = collect();
                $skippedCards = [];

                foreach ($userCards as $card) {
                    $class = $match->classify($card);
                    $ok = in_array($class['status'], [CardPolicyTemplateMatch::DEFAULT, CardPolicyTemplateMatch::CUSTOMIZED], true)
                        && $resolver->templateHasMaps((int) $class['template_id']);

                    if ($ok) {
                        $eligible->push($card);
                    } else {
                        $skippedCards[] = $card->name.' ('.$this->whyNot($class['status']).')';
                    }
                }

                if ($eligible->isEmpty()) {
                    $results[$userId] = ['status' => 'không có thẻ áp được', 'cards' => [], 'skipped_cards' => $skippedCards, 'details' => []];

                    continue;
                }

                $hasMccTx = Transaction::query()->whereIn('user_card_id', $userCards->pluck('id'))
                    ->whereNotNull('mcc')->where('mcc', '<>', '')->exists();

                $db->beginTransaction(); // savepoint của User này

                // Giao dịch cũ có MCC (chưa đối chiếu) trong kỳ chưa chốt của các thẻ được áp.
                $legacy = Transaction::query()->whereIn('user_card_id', $eligible->pluck('id'))
                    ->whereNotNull('mcc')->where('mcc', '<>', '')->whereNull('mcc_resolution')
                    ->whereNotNull('statement_period_id')->with('statementPeriod')->orderBy('id')->get()
                    ->reject(fn (Transaction $t): bool => $skipOld || $t->statementPeriod === null || $t->statementPeriod->isFinalized());
                $periodIds = $legacy->pluck('statement_period_id')->unique()->values();
                $before = $periodIds->mapWithKeys(fn ($id) => [$id => $this->snapshot((int) $id)])->all();

                foreach ($eligible as $card) {
                    $card->forceFill(['mcc_mapping_enabled' => true])->save();
                }

                $planned = [];
                foreach ($legacy as $t) {
                    $card = $eligible->firstWhere('id', $t->user_card_id);
                    $chosen = $t->category_id === null ? null : (int) $t->category_id;
                    $r = $resolver->resolve($resolver->templateIdFor($card), $t->mcc, $chosen);
                    $planned[$t->id] = ['card' => $card->name, 'date' => $t->transaction_date?->format('d/m/Y'), 'mcc' => $t->mcc,
                        'amount' => $t->amount, 'from' => $chosen, 'to' => $r['category_id'], 'status' => $r['status'], 'period' => (int) $t->statement_period_id];
                    $t->forceFill([
                        'category_id' => $r['category_id'],
                        'user_category_id' => $r['category_id'] !== $chosen ? $chosen : null,
                        'mcc_resolution' => $r['status'],
                    ])->save();
                }

                foreach ($periodIds as $periodId) {
                    $period = StatementPeriod::query()->findOrFail($periodId);
                    $records->calculatePeriod($eligible->firstWhere('id', $period->user_card_id) ?? $period->userCard, $period);
                }

                $after = $periodIds->mapWithKeys(fn ($id) => [$id => $this->snapshot((int) $id)])->all();
                $changes = $this->changes($before, $after, $planned);

                $warningsOnly = $changes !== [] && collect($changes)->every(fn (array $c): bool => $c['thay_doi'] === 'cảnh báo');

                if ($changes === [] || ($acceptWarnings && $warningsOnly) || $acceptChanges) {
                    $db->commit(); // nhả savepoint
                    $results[$userId] = [
                        'status' => match (true) {
                            $skipOld => 'áp cho giao dịch mới — giao dịch cũ giữ nguyên',
                            $changes !== [] && ! $warningsOnly => 'Admin duyệt — áp + chuyển giao dịch cũ (có đổi tiền/danh mục)',
                            $changes !== [] => 'chỉ thêm cảnh báo (tiền giữ nguyên) ⇒ áp',
                            $hasMccTx => 'đã nhập MCC — không đổi gì ⇒ áp',
                            default => 'chưa nhập MCC ⇒ áp',
                        },
                        'cards' => $eligible->pluck('name')->all(), 'skipped_cards' => $skippedCards, 'details' => $changes,
                    ];

                    continue;
                }

                $db->rollBack(); // về savepoint: User này giữ nguyên hoàn toàn
                foreach ($eligible as $card) {
                    $card->forceFill(['mcc_mapping_enabled' => null])->syncOriginal();
                }
                $results[$userId] = ['status' => 'CÓ THAY ĐỔI ⇒ giữ nguyên, chờ quyết định', 'cards' => $eligible->pluck('name')->all(), 'skipped_cards' => $skippedCards, 'details' => $changes];
            }

            $write ? $db->commit() : $db->rollBack();
        } catch (Throwable $e) {
            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }

            throw $e;
        }

        $this->report($results, $who, $write);

        return self::SUCCESS;
    }

    private function whyNot(string $status): string
    {
        return match ($status) {
            CardPolicyTemplateMatch::NO_POLICY => 'chưa có chính sách',
            CardPolicyTemplateMatch::NO_TEMPLATE => 'chính sách tự tạo',
            CardPolicyTemplateMatch::USER_TEMPLATE => 'mẫu của User',
            default => 'mẫu chưa có ánh xạ',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(int $periodId): array
    {
        $period = StatementPeriod::query()->findOrFail($periodId);

        return [
            'period' => ['spend' => (string) $period->total_eligible_spend, 'cashback' => (string) $period->total_cashback],
            'tx' => Transaction::query()->where('statement_period_id', $periodId)->with('category')->orderBy('id')->get()
                ->mapWithKeys(fn (Transaction $t): array => [$t->id => [
                    'cashback' => (string) ($t->cashback_amount_snapshot ?? ''),
                    'percent' => (string) ($t->cashback_percent_snapshot ?? ''),
                    'eligible' => $t->is_eligible === null ? null : (bool) $t->is_eligible,
                    'reason' => $t->ineligible_reason,
                    'category' => $t->category?->name,
                    'warning' => $t->mccWarning(),
                ]])->all(),
        ];
    }

    /**
     * Mọi giao dịch (kể cả không có MCC) bị đổi tiền / danh mục / cảnh báo + tổng kỳ.
     *
     * @return array<int, array<string, mixed>>
     */
    private function changes(array $before, array $after, array $planned): array
    {
        $out = [];

        foreach ($after as $periodId => $a) {
            $b = $before[$periodId];

            foreach ($a['tx'] as $id => $now) {
                $was = $b['tx'][$id] ?? null;
                if ($was === $now) {
                    continue;
                }

                $what = [];
                if (($was['cashback'] ?? '') !== $now['cashback'] || ($was['percent'] ?? '') !== $now['percent'] || ($was['eligible'] ?? null) !== $now['eligible'] || ($was['reason'] ?? null) !== $now['reason']) {
                    $what[] = 'tiền';
                }
                if (($was['category'] ?? null) !== $now['category']) {
                    $what[] = 'danh mục';
                }
                if (($was['warning'] ?? null) !== $now['warning']) {
                    $what[] = 'cảnh báo';
                }

                $p = $planned[$id] ?? null;
                $out[] = [
                    'tx' => $id,
                    'the' => $p['card'] ?? '',
                    'ngay' => $p['date'] ?? '',
                    'mcc' => $p['mcc'] ?? '(không MCC — đổi do tổng kỳ)',
                    'so_tien' => $p['amount'] ?? '',
                    'thay_doi' => implode(', ', $what),
                    'danh_muc' => ($was['category'] ?? '').(($was['category'] ?? null) !== $now['category'] ? ' → '.$now['category'] : ''),
                    'cashback' => ($was['cashback'] ?? '').(($was['cashback'] ?? '') !== $now['cashback'] ? ' → '.$now['cashback'] : ''),
                    'chenh' => round((float) $now['cashback'] - (float) ($was['cashback'] ?? 0), 2),
                    'canh_bao_moi' => ($was['warning'] ?? null) !== $now['warning'] ? (string) $now['warning'] : '',
                ];
            }
        }

        return $out;
    }

    private function report(array $results, callable $who, bool $write): void
    {
        $dir = storage_path('app/backups/credit-card');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = $dir.'/mcc-mapping-rollout-'.now()->format('Y-m-d_His').($write ? '' : '-dry').'.csv';
        $csv = fopen($file, 'w');
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, ['user', 'ket_qua', 'the_ap_dung', 'the_khong_ap_duoc', 'giao_dich', 'the', 'ngay', 'mcc', 'so_tien', 'thay_doi', 'danh_muc', 'cashback', 'chenh', 'canh_bao_moi']);

        $summary = [];
        foreach ($results as $userId => $r) {
            $summary[$r['status']] = ($summary[$r['status']] ?? 0) + 1;
            $base = [$who((int) $userId), $r['status'], implode('; ', $r['cards']), implode('; ', $r['skipped_cards'])];
            if ($r['details'] === []) {
                fputcsv($csv, $base);
            }
            foreach ($r['details'] as $d) {
                fputcsv($csv, array_merge($base, array_values($d)));
            }
        }
        fclose($csv);

        $this->table(['Kết quả', 'Số User'], collect($summary)->map(fn ($n, $s) => [$s, $n])->values()->all());
        $this->info(($write ? 'ĐÃ LƯU. ' : 'Chạy thử — đã hoàn tác, không ghi gì. ').'Báo cáo: '.$file);
    }
}
