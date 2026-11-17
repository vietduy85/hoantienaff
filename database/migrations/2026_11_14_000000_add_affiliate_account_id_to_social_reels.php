<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kho Reels theo Affiliate ID: mỗi Reels thuộc một ID (Page đăng Reels liên kết với ID đó).
 * Chỉ thêm 1 cột cho phép trống, không sửa dữ liệu: Reels cũ (NULL) thuộc ID đang chạy lúc chuyển sang
 * cấu hình theo ID (xem ReelAccounts::legacyIds()).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('social_reels', 'affiliate_account_id')) {
            Schema::table('social_reels', function (Blueprint $table) {
                $table->foreignId('affiliate_account_id')->nullable()->after('platform')
                    ->constrained('affiliate_accounts')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('social_reels', 'affiliate_account_id')) {
            Schema::table('social_reels', function (Blueprint $table) {
                $table->dropConstrainedForeignId('affiliate_account_id');
            });
        }
    }
};
