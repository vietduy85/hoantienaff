<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Xoá tài khoản theo yêu cầu: người dùng gửi yêu cầu (deletion_requested_at),
 * Admin duyệt ⇒ ẩn danh + khoá (closed_at). Không xoá dòng users để giữ sổ ví / đơn / lệnh rút.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('deletion_requested_at')->nullable()->after('last_login_at');
            $table->timestamp('closed_at')->nullable()->after('deletion_requested_at');
            $table->index('deletion_requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['deletion_requested_at']);
            $table->dropColumn(['deletion_requested_at', 'closed_at']);
        });
    }
};
