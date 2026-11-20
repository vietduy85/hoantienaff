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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Xử lý lại giao dịch CŨ có MCC (`mcc_resolution` NULL) theo bảng ánh xạ MCC → danh mục.
 *
 * An toàn tiền (chốt 19/11/2026):
 *   - Chỉ thẻ dùng ĐÚNG chính sách mặc định của mẫu hệ thống; thẻ User đã chỉnh ⇒ bỏ qua.
 *   - Kỳ đã chốt ⇒ bỏ qua.
 *   - MẶC ĐỊNH giữ nguyên tiền: xử lý TỪNG KỲ trong savepoint; nếu kỳ đó có bất kỳ thay đổi
 *     nào về cashback / tỷ lệ / trạng thái được hoàn / tổng kỳ ⇒ hoàn tác riêng kỳ đó, giữ
 *     cách tính cũ và ghi vào báo cáo. `--allow-cashback-change` mới cho phép đổi tiền.
 *   - Mặc định CHẠY THỬ (rollback toàn bộ); `--write` mới lưu.
 *
 *   php artisan credit-card:mcc-recategorize
 *   php artisan credit-card:mcc-recategorize --write
 */
class CreditCardRecategorizeMccTransactions extends Command
{
    protected $signature = 'credit-card:mcc-recategorize
        {--write : Lưu thay đổi (mặc định chạy thử rồi hoàn tác)}
        {--allow-cashback-change : Cho phép kỳ bị đổi tiền cashback (mặc định: kỳ nào đổi tiền thì giữ nguyên)}';

    protected $description = 'Đổi danh mục giao dịch cũ có MCC theo ánh xạ chính sách (mặc định chạy thử, không đổi tiền cashback)';

    public function handle(MccCategoryResolver $resolver, CardPolicyTemplateMatch $match, CashbackRecordService $records): int
    {
        $write = (bool) $this->option('write');
        $allowMoney = (bool) $this->option('allow-cashback-change');
        $db = DB::connection('creditcard');

        $legacy = Transaction::query()
            ->whereNotNull('mcc')->where('mcc', '<>', '')->whereNull('mcc_resolution')
            ->with(['userCard.currentPolicy', 'statementPeriod', 'category'])
            ->orderBy('id')
            ->get();

        /** @var array<int, array<string, mixed>> $rows transaction_id => kết quả */
        $rows = [];
        $byPeriod = [];

        foreach ($legacy as $t) {
            $card = $t->userCard;
            $skip = match (true) {
                $card === null => 'thẻ đã ẩn',
                $t->statementPeriod === null => 'chưa có kỳ',
                $t->statementPeriod->isFinalized() => 'kỳ đã chốt',
                default => null,
            };

            if ($skip === null) {
                $class = $match->classify($card);
                $skip = match ($class['status']) {
                    CardPolicyTemplateMatch::DEFAULT => $resolver->templateHasMaps((int) $class['template_id']) ? null : 'mẫu chưa có ánh xạ',
                    CardPolicyTemplateMatch::CUSTOMIZED => 'User đã chỉnh chính sách',
                    default => 'không theo mẫu hệ thống',
                };
            }

            if ($skip !== null) {
                $rows[$t->id] = ['skip' => $skip];

                continue;
            }

            $byPeriod[(int) $t->statement_period_id][] = $t;
        }

        $db->beginTransaction();

        try {
            foreach ($byPeriod as $periodId => $transactions) {
                $card = $transactions[0]->userCard;
                $before = $this->snapshot($periodId);
                $db->beginTransaction(); // savepoint của riêng kỳ này
                $planned = [];

                foreach ($transactions as $t) {
                    $chosen = $t->category_id === null ? null : (int) $t->category_id;
                    $r = $resolver->resolve($resolver->templateIdFor($card), $t->mcc, $chosen);
                    $planned[$t->id] = ['status' => $r['status'], 'from' => $chosen, 'to' => $r['category_id']];

                    $t->forceFill([
                        'category_id' => $r['category_id'],
                        'user_category_id' => $r['category_id'] !== $chosen ? $chosen : null,
                        'mcc_resolution' => $r['status'],
                    ])->save();
                }

                $records->calculatePeriod($card, StatementPeriod::query()->findOrFail($periodId));
                $after = $this->snapshot($periodId);
                $moneyChanged = $before !== $after;

                if ($moneyChanged && ! $allowMoney) {
                    $db->rollBack(); // về savepoint: kỳ này giữ nguyên như cũ

                    foreach ($planned as $id => $p) {
                        $moneyOnly = $this->withoutWarnings($before) !== $this->withoutWarnings($after);
                        $rows[$id] = $p + [
                            'skip' => $moneyOnly ? 'sẽ đổi tiền cashback của kỳ' : 'sẽ đổi cảnh báo MCC User thấy',
                            'diff' => $this->diff($before, $after, $id),
                            'period_diff' => $this->periodDiff($before, $after),
                        ];
                    }

                    continue;
                }

                $db->commit(); // nhả savepoint

                foreach ($planned as $id => $p) {
                    $rows[$id] = $p + ['diff' => $this->diff($before, $after, $id), 'period_diff' => $this->periodDiff($before, $after)];
                }
            }

            $write ? $db->commit() : $db->rollBack();
        } catch (Throwable $e) {
            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }

            throw $e;
        }

        $this->report($legacy, $rows, $match, $write);

        return self::SUCCESS;
    }

    /**
     * Mọi con số liên quan tới tiền của một kỳ: tổng kỳ + từng giao dịch trong kỳ.
     *
     * @return array<string, mixed>
     */
    private function snapshot(int $periodId): array
    {
        $period = StatementPeriod::query()->findOrFail($periodId);

        return [
            'period' => [
                'spend' => (string) $period->total_eligible_spend,
                'cashback' => (string) $period->total_cashback,
            ],
            'tx' => Transaction::query()->where('statement_period_id', $periodId)->with('category')->orderBy('id')->get()
                ->mapWithKeys(fn (Transaction $t): array => [$t->id => [
                    'cashback' => (string) ($t->cashback_amount_snapshot ?? ''),
                    'percent' => (string) ($t->cashback_percent_snapshot ?? ''),
                    'eligible' => $t->is_eligible === null ? null : (bool) $t->is_eligible,
                    'reason' => $t->ineligible_reason,
                    // Cảnh báo ⚠ về MCC hiện cho User trong lịch sử giao dịch — đổi cũng là đổi
                    // thông tin cashback User thấy ⇒ coi như "thay đổi", giữ nguyên kỳ.
                    'warning' => $t->mccWarning(),
                ]])->all(),
        ];
    }

    private function withoutWarnings(array $snapshot): array
    {
        $snapshot['tx'] = array_map(fn (array $t): array => array_diff_key($t, ['warning' => true]), $snapshot['tx']);

        return $snapshot;
    }

    private function diff(array $before, array $after, int $id): float
    {
        return round((float) ($after['tx'][$id]['cashback'] ?? 0) - (float) ($before['tx'][$id]['cashback'] ?? 0), 2);
    }

    private function periodDiff(array $before, array $after): float
    {
        return round((float) $after['period']['cashback'] - (float) $before['period']['cashback'], 2);
    }

    private function report(Collection $legacy, array $rows, CardPolicyTemplateMatch $match, bool $write): void
    {
        $categories = DB::connection('creditcard')->table('credit_card_categories')->pluck('name', 'id');
        $templates = DB::connection('creditcard')->table('credit_card_policy_templates')->pluck('name', 'id');
        $userIds = $legacy->pluck('userCard.user_id')->filter()->unique();
        $users = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');
        $who = fn (?UserCard $card): string => $card === null ? '(thẻ đã ẩn)' : (string) ($users[$card->user_id]->name ?? ('user '.$card->user_id));

        $dir = storage_path('app/backups/credit-card');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = $dir.'/mcc-recategorize-'.now()->format('Y-m-d_His').($write ? '' : '-dry').'.csv';
        $csv = fopen($file, 'w');
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, ['user', 'the', 'mau_chinh_sach', 'ngay', 'mcc', 'so_tien', 'ket_qua', 'danh_muc_truoc', 'danh_muc_sau', 'chenh_cashback_gd', 'chenh_cashback_ky']);

        $summary = [];
        foreach ($legacy as $t) {
            $row = $rows[$t->id] ?? ['skip' => '?'];
            $result = isset($row['skip']) ? 'bỏ qua: '.$row['skip'] : 'áp dụng: '.$row['status'];
            $summary[$result] = ($summary[$result] ?? 0) + 1;
            $templateId = $t->userCard === null ? null : $match->classify($t->userCard)['template_id'];

            fputcsv($csv, [
                $who($t->userCard), $t->userCard?->name, $templates[$templateId ?? 0] ?? '',
                $t->transaction_date?->format('d/m/Y'), $t->mcc, $t->amount, $result,
                $categories[$row['from'] ?? $t->category_id] ?? '', isset($row['to']) ? ($categories[$row['to']] ?? '') : '',
                $row['diff'] ?? '', $row['period_diff'] ?? '',
            ]);
        }
        fclose($csv);

        ksort($summary);
        $this->table(['Kết quả', 'Số giao dịch'], collect($summary)->map(fn ($n, $s) => [$s, $n])->values()->all());
        $this->info(($write ? 'ĐÃ LƯU. ' : 'Chạy thử — đã hoàn tác, không ghi gì. ').'Báo cáo: '.$file);
    }
}
