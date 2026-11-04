<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mã ngành Shopee của sản phẩm trong đơn (từ Product Data API: catIds). Dùng ngành gốc để nhận diện
 * đơn thời trang (cào xu) thay cho quy tắc "HH Sàn = 7%" (thể thao cũng 7%, thời trang có thể khác 7%).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('shopee_cat_id')->nullable()->after('category_l3');
            $table->unsignedBigInteger('shopee_root_cat_id')->nullable()->after('shopee_cat_id');
            $table->timestamp('shopee_category_checked_at')->nullable()->after('shopee_root_cat_id');
            $table->index('shopee_root_cat_id');
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_order_items', function (Blueprint $table) {
            $table->dropIndex(['shopee_root_cat_id']);
            $table->dropColumn(['shopee_cat_id', 'shopee_root_cat_id', 'shopee_category_checked_at']);
        });
    }
};
