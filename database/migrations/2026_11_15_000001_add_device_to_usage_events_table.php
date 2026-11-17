<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thống kê truy cập: ghi thêm loại thiết bị (mobile / pc, suy từ User-Agent lúc nhận sự kiện)
 * để trang quản trị biết người dùng vào bằng điện thoại, máy tính hay cả hai.
 *
 * Cột cho phép NULL (dòng cũ trước migration = không rõ). Chỉ mục (user_id, device) phục vụ
 * truy vấn "thiết bị của các người dùng đang xem". Rollback: bỏ chỉ mục + cột (chỉ là số liệu thống kê).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->string('device', 8)->nullable()->after('event');
            $table->index(['user_id', 'device']);
        });
    }

    public function down(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'device']);
            $table->dropColumn('device');
        });
    }
};
