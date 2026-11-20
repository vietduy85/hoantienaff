<?php

namespace App\Console\Commands;

use App\Models\CreditCard\Bank;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\PolicyTemplate;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tạo MẪU THẺ HỆ THỐNG MỚI trên DB đang chạy từ plan trong
 * `CreditCardSeeder::seedResearchedTemplates`, CHỈ cho các slug chỉ định.
 *
 * Không chạy lại phần seeder khác (ngân hàng, danh mục, combo, template cũ) ⇒ không ghi đè
 * dữ liệu admin đã sửa. Ngân hàng / danh mục / combo lấy từ DB theo slug; plan dùng combo
 * chưa có trên DB ⇒ báo lỗi, không ghi gì. Slug đã có template ⇒ bỏ qua.
 *
 *   php artisan credit-card:seed-templates msb-visa-travel eximbank-visa-platinum-cashback --dry-run
 *   php artisan credit-card:seed-templates msb-visa-travel eximbank-visa-platinum-cashback
 */
class CreditCardSeedTemplates extends Command
{
    protected $signature = 'credit-card:seed-templates
                            {slugs* : Slug mẫu thẻ (khoá `slug` trong plan của seeder)}
                            {--dry-run : Chạy thử rồi hoàn tác, chỉ in kết quả}';

    protected $description = 'Tạo mẫu thẻ hệ thống mới theo slug từ CreditCardSeeder (không đụng mẫu cũ)';

    public function handle(CreditCardSeeder $seeder): int
    {
        $slugs = array_values(array_unique((array) $this->argument('slugs')));
        $existing = PolicyTemplate::query()->system()->whereIn('slug', $slugs)->pluck('slug')->all();

        foreach ($existing as $slug) {
            $this->components->warn("Bỏ qua {$slug}: mẫu đã tồn tại (sửa trên màn hình quản trị chính sách).");
        }

        $slugs = array_values(array_diff($slugs, $existing));

        if ($slugs === []) {
            $this->components->info('Không có mẫu nào cần tạo.');

            return self::SUCCESS;
        }

        $banks = Bank::query()->get()->keyBy('slug')->all();
        $categories = Category::query()->where('scope', Category::SCOPE_SYSTEM)->get()->keyBy('slug')->all();
        $combos = CategoryCombo::query()->where('scope', CategoryCombo::SCOPE_SYSTEM)->get()->keyBy('slug')->all();

        $seeder->onlySlugs = $slugs;
        $db = DB::connection('creditcard');
        $db->beginTransaction();

        try {
            $seeder->seedResearchedTemplates($banks, $categories, $combos);
        } catch (Throwable $e) {
            $db->rollBack();
            $this->components->error('Không tạo được (đã hoàn tác): '.$e->getMessage());
            $this->line('Thường do plan dùng ngân hàng / danh mục / combo chưa có trên DB — tạo trước ở màn hình quản trị.');

            return self::FAILURE;
        }

        $created = PolicyTemplate::query()->system()->whereIn('slug', $slugs)->with('blueprint.tiers.tierCategoryRules')->get();

        foreach ($created as $template) {
            $rules = $template->blueprint?->tiers->sum(fn ($tier) => $tier->tierCategoryRules->count()) ?? 0;
            $this->components->twoColumnDetail("#{$template->id} {$template->name}", "từ khoá \"{$template->applicable_product_match}\" · {$rules} rule");
        }

        foreach (array_diff($slugs, $created->pluck('slug')->all()) as $missing) {
            $this->components->warn("Không có plan nào có slug {$missing} trong CreditCardSeeder.");
        }

        if ($this->option('dry-run')) {
            $db->rollBack();
            $this->components->info('Chạy thử — đã hoàn tác, chưa ghi DB.');

            return self::SUCCESS;
        }

        $db->commit();
        $this->components->info('Đã tạo. Bước tiếp: credit-card:migrate (hồ sơ MCC) rồi credit-card:mcc-map-build --template=<id> --write.');

        return self::SUCCESS;
    }
}
