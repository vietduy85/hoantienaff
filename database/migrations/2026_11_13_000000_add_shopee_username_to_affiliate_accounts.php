<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tên tài khoản Shopee Affiliate của mỗi Affiliate ID (VD: duyvinaaff). API AddLiveTag trả tên này
 * trong trường `affiliate` của từng dòng đơn, kể cả khi một API key lấy đơn của nhiều ID, nên dùng
 * để gắn nhãn đơn đúng ID. Chỉ thêm 1 cột cho phép trống, không đổi dữ liệu cũ.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('affiliate_accounts', 'shopee_username')) {
            Schema::table('affiliate_accounts', function (Blueprint $table) {
                $table->string('shopee_username', 64)->nullable()->after('name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('affiliate_accounts', 'shopee_username')) {
            Schema::table('affiliate_accounts', function (Blueprint $table) {
                $table->dropColumn('shopee_username');
            });
        }
    }
};
