<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yêu cầu xóa dữ liệu / ngắt kết nối Facebook, Instagram (trang công khai /data-deletion).
 * Chỉ tạo bảng mới, không đụng bảng cũ. Bảng KHÔNG chứa access token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_deletion_requests', function (Blueprint $table) {
            $table->id();
            // Mã tra cứu công khai (người gửi dùng cùng email để xem trạng thái).
            $table->string('reference', 20)->unique();
            $table->string('email', 191)->index();
            // facebook | instagram | both
            $table->string('platform', 20);
            // Tên / ID / URL tài khoản cần ngắt kết nối do người gửi tự khai (chưa được tin cậy).
            $table->string('account', 191);
            // pending_verification | verified | completed | rejected
            $table->string('status', 30)->default('pending_verification')->index();
            // Chỉ lưu băm SHA-256 của mã xác minh; xóa sau khi xác minh.
            $table->string('verification_token_hash', 64)->nullable();
            $table->timestamp('verification_sent_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('admin_note')->nullable();
            // Tóm tắt kết quả xử lý (số lượng, nền tảng đã ngắt) — không chứa token.
            $table->text('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_deletion_requests');
    }
};
