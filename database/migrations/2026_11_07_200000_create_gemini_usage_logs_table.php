<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nhật ký chi phí MỖI lượt gọi Gemini (nhập giao dịch thẻ bằng giọng nói / ảnh).
 *
 * Mỗi dòng CHỐT số liệu tại thời điểm gọi (token, tỷ giá, hệ số, tiền): admin đổi
 * bảng giá sau này không làm đổi lịch sử. Chưa có cột liên quan tới ví/xu —
 * `charge_vnd` mới là số "sẽ tính khách", chưa trừ vào đâu cả.
 *
 * Bảng mới, chỉ thêm; rollback = drop bảng (không ảnh hưởng dữ liệu cũ).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gemini_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('kind', 10)->comment('audio | image');

            $table->unsignedInteger('text_tokens')->default(0);
            $table->unsignedInteger('image_tokens')->default(0);
            $table->unsignedInteger('audio_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedSmallInteger('rows_count')->default(0)->comment('Số giao dịch AI trả về (0 = vẫn bị tính tiền nhưng không ra gì)');

            $table->decimal('cost_usd', 14, 8)->comment('Chi phí thực tế Gemini theo bảng giá lúc gọi');
            $table->decimal('usd_vnd', 12, 2);
            $table->decimal('markup', 8, 4)->comment('Hệ số tính phí khách lúc gọi (1.1 = gấp 1,1 lần chi phí thực)');
            $table->decimal('cost_vnd', 14, 4);
            $table->decimal('charge_vnd', 14, 4)->comment('= cost_vnd x markup');

            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gemini_usage_logs');
    }
};
