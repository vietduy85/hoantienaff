<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lưu tên Page đã đăng từng comment Reels, để đổi Page cho bot mà lịch sử vẫn đúng.
 * Chỉ thêm 1 cột cho phép trống; comment Facebook cũ được điền tên Page hiện tại của bot.
 */
return new class extends Migration
{
    private const PAGE_KEY = 'social.reels.bot_page_name';

    public function up(): void
    {
        if (! Schema::hasColumn('social_reel_comments', 'page_name')) {
            Schema::table('social_reel_comments', function (Blueprint $table) {
                $table->string('page_name', 150)->nullable()->after('platform');
            });
        }

        $name = trim((string) Setting::get(self::PAGE_KEY, ''));
        if ($name === '') {
            $name = 'Trai Cay Gia Si';
            Setting::set(self::PAGE_KEY, $name);
        }

        DB::table('social_reel_comments')
            ->where('platform', 'facebook')
            ->whereNull('page_name')
            ->update(['page_name' => $name]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('social_reel_comments', 'page_name')) {
            Schema::table('social_reel_comments', function (Blueprint $table) {
                $table->dropColumn('page_name');
            });
        }
    }
};
