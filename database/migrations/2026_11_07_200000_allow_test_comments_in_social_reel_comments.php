<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cho phép ghi lại comment thử của admin (không gắn với link của user nào):
 * link_request_id nullable + cờ is_test. Chỉ nới ràng buộc, không đổi dữ liệu cũ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_reel_comments', function (Blueprint $table) {
            $table->unsignedBigInteger('link_request_id')->nullable()->change();
            $table->boolean('is_test')->default(false)->after('platform');
        });
    }

    public function down(): void
    {
        // Comment thử không có link_request_id nên phải bỏ đi trước khi đặt lại NOT NULL.
        DB::table('social_reel_comments')->whereNull('link_request_id')->delete();

        Schema::table('social_reel_comments', function (Blueprint $table) {
            $table->dropColumn('is_test');
            $table->unsignedBigInteger('link_request_id')->nullable(false)->change();
        });
    }
};
