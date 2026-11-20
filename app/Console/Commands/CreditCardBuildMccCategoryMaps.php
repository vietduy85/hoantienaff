<?php

namespace App\Console\Commands;

use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use Illuminate\Console\Command;

/**
 * Sinh bảng ánh xạ MCC → danh mục của từng mẫu chính sách từ hồ sơ MCC.
 *
 * Mặc định CHỈ CHẠY THỬ: in thống kê + ghi báo cáo CSV từng dòng hồ sơ (khớp theo tên,
 * theo danh mục mặc định của MCC, hay không khớp) để admin duyệt. `--write` mới ghi DB;
 * chạy lại chỉ thay dòng sinh từ hồ sơ, giữ dòng admin thêm tay.
 *
 *   php artisan credit-card:mcc-map-build
 *   php artisan credit-card:mcc-map-build --template=14 --write
 */
class CreditCardBuildMccCategoryMaps extends Command
{
    protected $signature = 'credit-card:mcc-map-build
                            {--template=* : Chỉ xử lý các template id này}
                            {--write : Ghi vào DB (mặc định chỉ chạy thử)}';

    protected $description = 'Sinh ánh xạ MCC → danh mục chính sách từ hồ sơ MCC (mặc định chạy thử)';

    public function handle(PolicyMccCategoryMapBuilder $builder): int
    {
        $ids = array_map('intval', (array) $this->option('template'));
        $ids = $ids === [] ? $builder->templateIdsWithProfiles() : $ids;
        $write = (bool) $this->option('write');

        $dir = storage_path('app/backups/credit-card');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = $dir.'/mcc-map-build-'.now()->format('Y-m-d_His').($write ? '' : '-dry').'.csv';
        $csv = fopen($file, 'w');
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, ['template_id', 'template', 'row_type', 'row', 'codes', 'mapped_codes', 'status', 'categories']);

        $totals = [];
        $summary = [];

        foreach (PolicyTemplate::query()->whereIn('id', $ids)->orderBy('id')->get() as $template) {
            $result = $builder->build($template, $write);

            foreach ($result['report'] as $line) {
                fputcsv($csv, array_values($line));
                $totals[$line['status']] = ($totals[$line['status']] ?? 0) + 1;
            }

            $summary[] = [$template->id, $template->name, count($result['report']), count($result['maps'])];
        }

        fclose($csv);

        $this->table(['#', 'Mẫu chính sách', 'Dòng hồ sơ', 'Cặp MCC→danh mục'], $summary);
        $this->table(['Trạng thái dòng', 'Số dòng'], collect($totals)->map(fn ($n, $s) => [$s, $n])->values()->all());
        $this->info(($write ? 'ĐÃ GHI vào DB. ' : 'Chạy thử — chưa ghi DB. ').'Báo cáo: '.$file);

        return self::SUCCESS;
    }
}
