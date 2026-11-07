<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mã ẩn thay username trong SubID của link affiliate (không lộ username, không dính ký tự đặc biệt).
 * Chỉ TẠO BẢNG MỚI; không đổi dữ liệu cũ. Mỗi user tối đa một mã, tạo khi cần.
 * Rollback: `migrate:rollback --step=1` (link đã phát hành bằng mã sẽ không còn đối soát được: chỉ
 * rollback khi chưa bật mã cho sàn nào).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_subid_map', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('code', 16)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_subid_map');
    }
};
