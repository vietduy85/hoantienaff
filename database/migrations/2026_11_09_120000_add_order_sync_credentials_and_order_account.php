<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Đồng bộ đơn Shopee / ShopeeFood theo TỪNG Affiliate ID.
 *
 * - `affiliate_accounts.sync_api_key`: API key AddLiveTag của ID này (lấy đơn Shopee).
 * - `affiliate_accounts.sync_cookie`: cookie ShopeeFood của ID này (lấy đơn ShopeeFood).
 *   Cả hai lưu MÃ HOÁ (cast `encrypted`), chỉ hiển thị trạng thái "đã cấu hình".
 * - `affiliate_order_items.affiliate_account_id`: đơn được lấy bằng thông tin đăng nhập của ID nào.
 *   Chỉ là NHÃN để thống kê; không đổi công thức hoa hồng / cashback / ví.
 *
 * Chỉ thêm cột nullable, không đụng dữ liệu hiện có. Đơn cũ để trống cho tới khi chạy
 * `php artisan affiliate:backfill-order-accounts` (có chế độ xem trước).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_accounts', function (Blueprint $table) {
            $table->text('sync_api_key')->nullable()->after('external_id');
            $table->text('sync_cookie')->nullable()->after('sync_api_key');
            $table->timestamp('sync_cookie_updated_at')->nullable()->after('sync_cookie');
        });

        Schema::table('affiliate_order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('affiliate_account_id')->nullable();
            $table->index('affiliate_account_id', 'aoi_affiliate_account_idx');
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_order_items', function (Blueprint $table) {
            $table->dropIndex('aoi_affiliate_account_idx');
            $table->dropColumn('affiliate_account_id');
        });

        Schema::table('affiliate_accounts', function (Blueprint $table) {
            $table->dropColumn(['sync_api_key', 'sync_cookie', 'sync_cookie_updated_at']);
        });
    }
};
