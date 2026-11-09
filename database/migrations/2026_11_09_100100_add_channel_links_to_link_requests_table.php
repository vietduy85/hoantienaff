<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link riêng theo kênh Reels (Facebook / Instagram) tạo cùng lúc với link thường.
 *
 * JSON dạng {"facebook": {"url": "...", "account_id": 3}, "instagram": {...}}.
 * Chỉ có khóa của kênh khi kênh đó dùng Affiliate ID KHÁC link thường; thiếu khóa
 * nghĩa là dùng thẳng `affiliate_url`. Cột nullable nên link cũ không bị ảnh hưởng.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('link_requests', function (Blueprint $table) {
            $table->json('channel_links')->nullable()->after('affiliate_url');
        });
    }

    public function down(): void
    {
        Schema::table('link_requests', function (Blueprint $table) {
            $table->dropColumn('channel_links');
        });
    }
};
