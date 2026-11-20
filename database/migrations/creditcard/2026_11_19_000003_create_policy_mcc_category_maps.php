<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ánh xạ MCC → danh mục của chính sách hoàn tiền (19/11/2026).
 *
 * 1. Ba danh mục hệ thống đặc biệt (nhận diện bằng slug — xem SpendCategoryTreatment):
 *      chi-tieu-khac                  : luôn tính theo "Danh mục còn lại" của chính sách.
 *      chi-tieu-khong-hoan-tien       : không hoàn tiền, VẪN tính vào doanh số.
 *      chi-tieu-khong-tinh-doanh-so   : không hoàn tiền, KHÔNG tính vào doanh số.
 * 2. `credit_card_policy_mcc_category_maps`: mỗi mẫu chính sách có bảng MCC → danh mục,
 *    sinh từ hồ sơ MCC rồi admin duyệt. Khi user nhập MCC, giao dịch được đổi về danh mục
 *    này lúc LƯU; engine chỉ tính theo danh mục của giao dịch.
 * 3. Giao dịch thêm `user_category_id` (danh mục user chọn trước khi bị đổi theo MCC) và
 *    `mcc_resolution` (kết quả đối chiếu). `mcc_resolution` NULL + có MCC = giao dịch cũ,
 *    engine giữ cách tính cũ cho tới khi được xử lý lại.
 *
 * Toàn bộ là thêm mới (bảng, cột nullable, dòng danh mục) ⇒ không đổi dữ liệu đang có.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const CATEGORIES = [
        'chi-tieu-khac' => ['Chi tiêu khác', 'Chi tiêu ngoài các danh mục hoàn tiền của thẻ — tính theo mức "Danh mục còn lại".'],
        'chi-tieu-khong-hoan-tien' => ['Chi tiêu không hoàn tiền', 'Không được hoàn tiền nhưng vẫn tính vào doanh số chi tiêu.'],
        'chi-tieu-khong-tinh-doanh-so' => ['Chi tiêu không tính doanh số', 'Không được hoàn tiền và không tính vào doanh số chi tiêu.'],
    ];

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);

        $sort = (int) $db->table('credit_card_categories')->max('sort_order');

        foreach (self::CATEGORIES as $slug => [$name, $description]) {
            $exists = $db->table('credit_card_categories')
                ->where('scope', 'system')->where('owner_user_id', 0)->where('slug', $slug)->exists();

            if (! $exists) {
                $db->table('credit_card_categories')->insert([
                    'scope' => 'system',
                    'owner_user_id' => 0,
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'is_active' => true,
                    'is_default' => false,
                    'sort_order' => ++$sort,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (! $schema->hasTable('credit_card_policy_mcc_category_maps')) {
            $schema->create('credit_card_policy_mcc_category_maps', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('policy_template_id');
                $table->foreign('policy_template_id', 'cc_pmcm_template_fk')
                    ->references('id')->on('credit_card_policy_templates')->cascadeOnDelete();
                $table->char('mcc', 4);
                $table->unsignedBigInteger('category_id');
                $table->foreign('category_id', 'cc_pmcm_category_fk')
                    ->references('id')->on('credit_card_categories')->cascadeOnDelete();
                // Khi một MCC thuộc nhiều danh mục (vd. combo TMĐT gồm Shopee, Lazada…):
                // danh mục user chọn nằm trong tập ⇒ giữ; không ⇒ đổi sang dòng chính.
                $table->boolean('is_primary')->default(true);
                $table->string('source', 20)->default('profile')->comment('profile | admin');
                $table->unsignedBigInteger('policy_mcc_row_id')->nullable()->comment('Dòng hồ sơ MCC sinh ra ánh xạ');
                $table->string('note', 500)->nullable();
                $table->timestamps();

                $table->unique(['policy_template_id', 'mcc', 'category_id'], 'cc_pmcm_template_mcc_category_unique');
                $table->index(['policy_template_id', 'mcc'], 'cc_pmcm_template_mcc_index');
            });
        }

        if (! $schema->hasColumn('credit_card_transactions', 'mcc_resolution')) {
            $schema->table('credit_card_transactions', function (Blueprint $table) {
                $table->unsignedBigInteger('user_category_id')->nullable()->after('category_id')
                    ->comment('Danh mục user chọn trước khi hệ thống đổi theo MCC');
                $table->string('mcc_resolution', 20)->nullable()->after('mcc')
                    ->comment('Kết quả đối chiếu MCC với ánh xạ chính sách');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);

        if ($schema->hasColumn('credit_card_transactions', 'mcc_resolution')) {
            $schema->table('credit_card_transactions', function (Blueprint $table) {
                $table->dropColumn(['user_category_id', 'mcc_resolution']);
            });
        }

        $schema->dropIfExists('credit_card_policy_mcc_category_maps');

        // Chỉ xoá danh mục đặc biệt khi chưa có giao dịch/rule nào dùng.
        $db = DB::connection($this->connection);
        foreach (array_keys(self::CATEGORIES) as $slug) {
            $id = $db->table('credit_card_categories')->where('scope', 'system')->where('slug', $slug)->value('id');
            if ($id !== null
                && ! $db->table('credit_card_transactions')->where('category_id', $id)->exists()
                && ! $db->table('credit_card_policy_tier_categories')->where('category_id', $id)->exists()) {
                $db->table('credit_card_categories')->where('id', $id)->delete();
            }
        }
    }
};
