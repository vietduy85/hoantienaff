<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bảng staging cho "Đồng bộ dữ liệu RCGV" (18/11/2026).
 *
 * Dữ liệu quét từ rcgv.vn CHỈ nằm ở đây để admin xem/đối chiếu; không bảng nào của
 * chính sách/hoàn tiền bị ghi tự động. Bảng mới hoàn toàn ⇒ không ảnh hưởng bản code cũ.
 * Rollback: drop bảng (không có dữ liệu nghiệp vụ nào phụ thuộc).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasTable('credit_card_rcgv_pages')) {
            return;
        }

        Schema::connection($this->connection)->create('credit_card_rcgv_pages', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10)->comment('card | mcc');
            $table->string('url_hash', 64)->unique()->comment('sha256(url) để unique an toàn độ dài');
            $table->string('url', 500);
            $table->string('slug', 191)->nullable();
            $table->char('mcc', 4)->nullable()->comment('Chỉ với kind=mcc');
            $table->string('title', 255)->nullable();
            $table->json('parsed')->nullable()->comment('Dữ liệu đã bóc tách');
            $table->string('content_hash', 64)->nullable()->comment('Hash của parsed, phát hiện thay đổi');
            $table->string('status', 12)->default('pending')
                ->comment('pending|new|changed|unchanged|applied|ignored|error');
            $table->string('error', 255)->nullable();
            $table->timestamp('source_modified_at')->nullable()->comment('dateModified (Yoast) của trang nguồn');
            $table->timestamp('fetched_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['kind', 'status']);
            $table->index('mcc');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('credit_card_rcgv_pages');
    }
};
