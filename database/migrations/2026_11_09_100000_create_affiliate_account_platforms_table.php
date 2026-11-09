<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Một Affiliate ID dùng được cho NHIỀU kênh (Shopee, ShopeeFood, Facebook, Instagram).
 *
 * Trước đây mỗi dòng `affiliate_accounts` gắn đúng một sàn (cột `platform`, `is_default`).
 * Bảng nối này là nguồn sự thật mới cho "ID này dùng được cho kênh nào" và "ID nào kênh đang
 * dùng" (`is_default`). Hai cột cũ được GIỮ NGUYÊN (không xoá, không đổi) để không mất dữ liệu và
 * rollback an toàn; code mới không đọc chúng nữa (`platform` chỉ còn là kênh đầu tiên,
 * cột NOT NULL cũ vẫn phải có giá trị).
 *
 * Dữ liệu hiện có được chép sang bảng nối nên hành vi tạo link không đổi sau khi migrate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_account_platforms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_account_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['affiliate_account_id', 'platform'], 'aff_acc_platform_unique');
            $table->index(['platform', 'is_default']);
        });

        $now = now();
        $managed = ['shopee', 'shopeefood', 'facebook', 'instagram'];

        // ID Shopee dùng được cho cả 4 kênh; kênh nào đang dùng ID nào (is_default) giữ đúng như cũ,
        // kênh mới (facebook, instagram) chưa dùng ID nào. TikTok / Lazada / AccessTrade giữ nguyên 1 dòng.
        DB::table('affiliate_accounts')->orderBy('id')->each(function ($account) use ($now, $managed) {
            $platforms = in_array($account->platform, $managed, true) ? $managed : [$account->platform];

            foreach ($platforms as $platform) {
                DB::table('affiliate_account_platforms')->insert([
                    'affiliate_account_id' => $account->id,
                    'platform' => $platform,
                    'is_default' => $platform === $account->platform && (bool) $account->is_default,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_account_platforms');
    }
};
