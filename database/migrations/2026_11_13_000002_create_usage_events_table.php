<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thống kê truy cập: mỗi dòng = một lần người dùng (đã đăng nhập) bấm / xem một mục được theo dõi.
 *
 * Bảng chỉ ghi thêm, giữ 60 ngày (`model:prune` hằng đêm xoá dòng cũ). Không lưu IP, URL hay
 * nội dung link — chỉ user_id, tên sự kiện (danh mục cố định ở App\Support\UsageEvents) và thời điểm.
 *
 * Một chỉ mục ghép (occurred_at, event, user_id) phủ mọi truy vấn báo cáo (lọc theo khoảng thời gian,
 * đếm theo sự kiện, đếm người duy nhất) mà vẫn giữ việc ghi nhẹ. Rollback: xoá bảng (chỉ chứa số liệu thống kê).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('event', 48);
            $table->dateTime('occurred_at');

            $table->index(['occurred_at', 'event', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_events');
    }
};
