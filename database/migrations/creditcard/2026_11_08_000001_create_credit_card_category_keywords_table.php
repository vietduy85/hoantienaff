<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Từ khóa → danh mục: ghi đè CỦA NGƯỜI DÙNG lên bộ từ khóa mặc định của hệ thống.
 *
 * Bộ mặc định nằm trong code (`DefaultCategoryKeywords`), KHÔNG lưu ở bảng này —
 * nên cập nhật mặc định không cần migrate dữ liệu và "đặt lại theo hệ thống" chỉ là
 * xóa các dòng của người dùng.
 *
 * Một dòng = một lựa chọn của một người dùng:
 *   - `category_id` có giá trị: thêm từ khóa riêng, hoặc đổi danh mục của từ khóa hệ thống.
 *   - `category_id` NULL: TẮT một từ khóa của hệ thống cho người dùng này.
 *
 * `owner_user_id` là logical reference tới `hoantienaff.users` (không FK cross-database),
 * NOT NULL để unique index thật sự được áp dụng (cùng cách `credit_card_categories`).
 *
 * Chỉ thêm bảng mới; rollback = drop bảng.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        Schema::connection($this->connection)->create('credit_card_category_keywords', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_user_id')->comment('users.id ở hoantienaff.users — logical reference, KHÔNG FK cross-database');
            $table->string('keyword', 100)->comment('Nguyên văn người dùng nhập');
            $table->string('keyword_key', 100)->comment('Dạng so khớp: chữ thường, bỏ dấu, gộp khoảng trắng');
            $table->unsignedBigInteger('category_id')->nullable()->comment('NULL = tắt từ khóa hệ thống này');
            $table->timestamps();

            $table->unique(['owner_user_id', 'keyword_key'], 'cc_category_keywords_owner_key_unique');
            $table->index('category_id');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('credit_card_category_keywords');
    }
};
