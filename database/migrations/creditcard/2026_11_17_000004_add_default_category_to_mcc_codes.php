<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Danh mục mặc định của mã MCC (17/11/2026) — "Gợi ý thẻ theo MCC" quy MCC về danh
 * mục để chạy engine như cũ, rồi mới áp hồ sơ MCC của từng thẻ (loại trừ / ngoài nhóm).
 *
 * Cột nullable, thêm mới ⇒ bản code cũ không bị ảnh hưởng. Chỉ điền mã đang trống
 * (không ghi đè chỉnh sửa của admin), bỏ qua slug không tồn tại.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('credit_card_mcc_codes', 'default_category_id')) {
            Schema::connection($this->connection)->table('credit_card_mcc_codes', function (Blueprint $table) {
                $table->foreignId('default_category_id')->nullable()->after('keywords')
                    ->comment('Danh mục mặc định khi người dùng chọn MCC thay cho danh mục')
                    ->constrained('credit_card_categories')->nullOnDelete();
            });
        }

        $this->fillDefaults();
    }

    public function fillDefaults(): void
    {
        $db = DB::connection($this->connection);
        $categoryIds = $db->table('credit_card_categories')
            ->where('scope', 'system')
            ->pluck('id', 'slug');

        foreach (require database_path('data/mcc_default_categories.php') as $mcc => $slug) {
            if (! isset($categoryIds[$slug])) {
                continue;
            }

            $db->table('credit_card_mcc_codes')
                ->where('mcc', (string) $mcc)
                ->whereNull('default_category_id')
                ->update(['default_category_id' => $categoryIds[$slug]]);
        }
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_mcc_codes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_category_id');
        });
    }
};
