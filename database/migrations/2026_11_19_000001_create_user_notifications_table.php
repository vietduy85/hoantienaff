<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thông báo ở chuông (cạnh avatar) — bảng MỚI, không đụng bảng nào khác.
 * Mỗi sự kiện (đơn mới, tiền hoàn vào ví, rút tiền, hạn thẻ…) là một dòng, chống trùng bằng
 * unique (user_id, dedupe_key). `created_at` = thời điểm SỰ KIỆN; dòng cũ hơn 30 ngày tự xoá.
 * Rollback: drop bảng (chỉ mất thông báo, không mất dữ liệu nghiệp vụ).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 10);   // aff | card
            $table->string('kind', 40);
            $table->string('dedupe_key', 150);
            $table->string('icon', 16)->nullable();
            $table->string('title', 255);
            $table->text('body')->nullable();
            $table->string('url', 500)->nullable();
            $table->boolean('external')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'dedupe_key']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
    }
};
