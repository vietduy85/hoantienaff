<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trạng thái hoa hồng thô từ AddLiveTag (`commission_status`: "Chưa chốt", "Chờ trả hoa hồng",
 * "Không hợp lệ"...). AddLiveTag gộp "đơn bị hủy" và "hoa hồng bị hủy" chung status_code=cancelled;
 * chỉ trường này tách được hai trường hợp (xem AffiliateOrderItem::isCommissionInvalid()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_order_items', function (Blueprint $table) {
            $table->string('commission_status', 50)->nullable()->after('affiliate_status');
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_order_items', function (Blueprint $table) {
            $table->dropColumn('commission_status');
        });
    }
};
