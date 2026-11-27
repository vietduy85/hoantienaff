<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lịch sử tin Admin gửi tới chuông thông báo của người dùng (Quản trị → Gửi tin nhắn).
 * Mỗi người nhận có một dòng ở user_notifications (dedupe_key "msg:{id}"); bảng này chỉ lưu lần gửi.
 * Chỉ thêm bảng mới — gỡ bằng rollback (drop bảng), không đụng dữ liệu khác.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_messages', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('body')->nullable();
            $table->string('url', 500)->nullable();
            $table->string('icon', 16)->nullable();
            $table->string('audience', 20);           // all | segment | users
            $table->string('segment', 30)->nullable();
            $table->json('recipient_ids')->nullable();  // chỉ lưu khi chọn từng người
            $table->unsignedInteger('recipient_count')->default(0);
            $table->boolean('push')->default(false);
            $table->unsignedInteger('push_sent')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_messages');
    }
};
