<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Sổ thu chi": ghi các khoản thu và chi KHÔNG qua thẻ tín dụng (tiền mặt, chuyển khoản).
 *
 * Hoàn toàn tách khỏi `credit_card_transactions`: bảng đó gắn với thẻ, kỳ sao kê và engine
 * hoàn tiền, còn sổ thu chi chỉ cần ngày, số tiền, loại và danh mục. Nhờ vậy không có
 * khoản thu nào lọt vào tổng chi tiêu của thẻ và không đụng tới luồng tính hoàn tiền.
 *
 * Danh mục riêng (`credit_card_cash_categories`): danh mục của thẻ thiên về nhóm hoàn tiền
 * (Shopee, Tiki, MCC…) nên không hợp để lập ngân sách thu chi. Bản đầu chỉ có danh mục hệ
 * thống (seed bên dưới); danh mục riêng của người dùng để bước sau.
 *
 * `user_id` là logical reference tới `hoantienaff.users` (không FK cross-database).
 * Số tiền luôn dương; `type` quyết định thu hay chi.
 *
 * Chỉ thêm bảng mới; rollback = drop hai bảng (mất dữ liệu sổ thu chi nếu đã có).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    /** @var list<array{0: string, 1: string, 2: string}> [kind, slug, name] theo thứ tự hiển thị */
    private const CATEGORIES = [
        ['expense', 'an-uong', 'Ăn uống'],
        ['expense', 'di-lai', 'Đi lại'],
        ['expense', 'nha-o-hoa-don', 'Nhà ở & hóa đơn'],
        ['expense', 'mua-sam', 'Mua sắm'],
        ['expense', 'suc-khoe', 'Sức khỏe'],
        ['expense', 'giao-duc', 'Giáo dục'],
        ['expense', 'giai-tri', 'Giải trí'],
        ['expense', 'gia-dinh-qua-tang', 'Gia đình & quà tặng'],
        ['expense', 'chi-khac', 'Chi khác'],
        ['income', 'luong', 'Lương'],
        ['income', 'thuong', 'Thưởng'],
        ['income', 'hoan-tien', 'Hoàn tiền'],
        ['income', 'lai-dau-tu', 'Lãi & đầu tư'],
        ['income', 'thu-khac', 'Thu khác'],
    ];

    public function up(): void
    {
        Schema::connection($this->connection)->create('credit_card_cash_categories', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10)->comment('income | expense');
            $table->string('slug', 60)->unique();
            $table->string('name', 100);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['kind', 'is_active', 'sort_order']);
        });

        Schema::connection($this->connection)->create('credit_card_cash_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->comment('users.id ở hoantienaff.users — logical reference, KHÔNG FK cross-database');
            $table->string('type', 10)->comment('income | expense');
            $table->decimal('amount', 18, 2)->comment('Luôn dương; type quyết định thu hay chi');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->date('entry_date');
            $table->string('merchant', 150)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'entry_date']);
            $table->index('category_id');
        });

        $now = now();
        $order = 0;

        foreach (self::CATEGORIES as [$kind, $slug, $name]) {
            $order += 10;

            DB::connection($this->connection)->table('credit_card_cash_categories')->insert([
                'kind' => $kind,
                'slug' => $slug,
                'name' => $name,
                'sort_order' => $order,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('credit_card_cash_entries');
        Schema::connection($this->connection)->dropIfExists('credit_card_cash_categories');
    }
};
