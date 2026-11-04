<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quản lý nhiều tài khoản Affiliate ID theo sàn.
 *
 * - affiliate_accounts: tên gợi nhớ + sàn + ID (ID lưu MÃ HOÁ vì với Lazada /
 *   AccessTrade "ID" chính là token).
 * - affiliate_account_user: gán riêng tài khoản cho từng người dùng theo sàn.
 * - link_requests.affiliate_account_id: link được tạo bằng tài khoản nào.
 *
 * Affiliate ID Shopee đang dùng (settings) được chuyển thành tài khoản mặc định
 * của Shopee và ShopeeFood để hành vi tạo link không đổi sau khi migrate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->string('name', 100);
            $table->text('external_id');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['platform', 'is_active']);
        });

        Schema::create('affiliate_account_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->foreignId('affiliate_account_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'platform']);
        });

        Schema::table('link_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('affiliate_account_id')->nullable()->after('platform');
            $table->index('affiliate_account_id');
        });

        $shopeeId = trim((string) DB::table('settings')
            ->where('key', 'affiliate.direct.shopee_affiliate_id')
            ->value('value'));

        if ($shopeeId !== '') {
            $now = now();

            foreach (['shopee', 'shopeefood'] as $platform) {
                DB::table('affiliate_accounts')->insert([
                    'platform' => $platform,
                    'name' => 'Tài khoản chính',
                    'external_id' => Crypt::encryptString($shopeeId),
                    'is_default' => true,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('link_requests', function (Blueprint $table) {
            $table->dropIndex(['affiliate_account_id']);
            $table->dropColumn('affiliate_account_id');
        });

        Schema::dropIfExists('affiliate_account_user');
        Schema::dropIfExists('affiliate_accounts');
    }
};
