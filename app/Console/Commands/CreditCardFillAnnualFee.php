<?php

namespace App\Console\Commands;

use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\AnnualFeeSuggestionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Điền "Phí thường niên" + "Chi tiêu cần đạt" cho thẻ user ĐANG TRỐNG, theo gợi ý của mẫu
 * hệ thống mà chính sách hiện tại của thẻ được sao từ (chính thức → RCGV).
 *
 * An toàn:
 *  - Chỉ ghi ô NULL (điều kiện `whereNull` ngay trong câu UPDATE ⇒ không ghi đè số user vừa nhập).
 *  - Thẻ không có chính sách / chính sách tự nhập ⇒ bỏ qua (không đoán theo tên thẻ).
 *  - Ghi file CSV mọi ô đã điền; `--rollback=<file>` đặt lại NULL những ô còn giữ đúng số đã điền.
 *  - Không đụng "Ngày tính phí tiếp theo", không tham gia tính hoàn tiền.
 *
 *   php artisan credit-card:fill-annual-fee --dry-run
 *   php artisan credit-card:fill-annual-fee
 *   php artisan credit-card:fill-annual-fee --rollback=storage/app/backups/credit-card/annual-fee-fill-....csv
 */
class CreditCardFillAnnualFee extends Command
{
    protected $signature = 'credit-card:fill-annual-fee
                            {--dry-run : Chỉ thống kê, không ghi}
                            {--rollback= : File CSV của lần điền trước để hoàn tác}';

    protected $description = 'Điền phí thường niên / chi tiêu cần đạt cho thẻ user đang trống (chính thức → RCGV)';

    private const FIELDS = ['annual_fee' => 'annual_fee_source', 'annual_fee_waiver_spend' => 'waiver_source'];

    public function handle(AnnualFeeSuggestionService $suggestions): int
    {
        if (is_string($this->option('rollback')) && $this->option('rollback') !== '') {
            return $this->rollback((string) $this->option('rollback'));
        }

        $db = DB::connection('creditcard');
        $cards = $db->table('credit_card_user_cards as uc')
            ->join('credit_card_policies as p', 'p.id', '=', 'uc.current_policy_id')
            ->whereNull('uc.deleted_at')
            ->whereNotNull('p.template_id')
            ->where(fn ($q) => $q->whereNull('uc.annual_fee')->orWhereNull('uc.annual_fee_waiver_spend'))
            ->get(['uc.id', 'uc.annual_fee', 'uc.annual_fee_waiver_spend', 'p.template_id']);

        $templates = PolicyTemplate::query()->whereIn('id', $cards->pluck('template_id')->unique())->get();
        $byTemplate = $suggestions->forTemplates($templates);

        $dry = (bool) $this->option('dry-run');
        $log = [];
        $stats = ['annual_fee' => ['official' => 0, 'rcgv' => 0], 'annual_fee_waiver_spend' => ['official' => 0, 'rcgv' => 0]];

        $db->transaction(function () use ($db, $cards, $byTemplate, $dry, &$log, &$stats) {
            foreach ($cards as $card) {
                $s = $byTemplate[(int) $card->template_id] ?? null;
                if ($s === null) {
                    continue;
                }
                foreach (self::FIELDS as $field => $sourceKey) {
                    if ($card->{$field} !== null || $s[$field] === null) {
                        continue;
                    }
                    $written = $dry ? 1 : $db->table('credit_card_user_cards')
                        ->where('id', $card->id)->whereNull($field)
                        ->update([$field => $s[$field], 'updated_at' => now()]);
                    if ($written === 1) {
                        $log[] = [$card->id, $field, $s[$field], $s[$sourceKey], $card->template_id];
                        $stats[$field][$s[$sourceKey]]++;
                    }
                }
            }
        });

        $this->components->twoColumnDetail('Thẻ có chính sách theo mẫu, còn ô trống', (string) $cards->count());
        $this->components->twoColumnDetail('Phí thường niên: chính thức / RCGV', $stats['annual_fee']['official'].' / '.$stats['annual_fee']['rcgv']);
        $this->components->twoColumnDetail('Chi tiêu cần đạt: chính thức / RCGV', $stats['annual_fee_waiver_spend']['official'].' / '.$stats['annual_fee_waiver_spend']['rcgv']);

        if ($dry) {
            $this->components->info('Chạy thử — chưa ghi gì.');

            return self::SUCCESS;
        }

        if ($log !== []) {
            $dir = storage_path('app/backups/credit-card');
            @mkdir($dir, 0775, true);
            $file = $dir.DIRECTORY_SEPARATOR.'annual-fee-fill-'.now()->format('Y-m-d_His').'.csv';
            $fh = fopen($file, 'w');
            fputcsv($fh, ['user_card_id', 'field', 'value', 'source', 'template_id']);
            foreach ($log as $row) {
                fputcsv($fh, $row);
            }
            fclose($fh);
            $this->components->info('Đã ghi '.count($log)." ô. File hoàn tác: {$file}");
        } else {
            $this->components->info('Không có ô nào cần điền.');
        }

        return self::SUCCESS;
    }

    private function rollback(string $file): int
    {
        if (! is_file($file) || ($fh = fopen($file, 'r')) === false) {
            $this->components->error("Không đọc được file: {$file}");

            return self::FAILURE;
        }

        $db = DB::connection('creditcard');
        fgetcsv($fh);
        $reverted = 0;
        $db->transaction(function () use ($db, $fh, &$reverted) {
            while (($row = fgetcsv($fh)) !== false) {
                [$id, $field, $value] = $row;
                if (! array_key_exists($field, self::FIELDS)) {
                    continue;
                }
                // Chỉ đặt lại khi ô còn giữ đúng số đã điền (user chưa sửa).
                $reverted += $db->table('credit_card_user_cards')
                    ->where('id', (int) $id)->where($field, $value)
                    ->update([$field => null, 'updated_at' => now()]);
            }
        });
        fclose($fh);

        $this->components->info("Đã hoàn tác {$reverted} ô.");

        return self::SUCCESS;
    }
}
