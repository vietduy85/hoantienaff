<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\UserCard;
use App\Services\CreditCard\CashbackRecordService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * MB JCB Platinum: trần 500.000đ/kỳ cho TỪNG luật Shopee, TikTok (26/11/2026, user duyệt).
 *
 * Thể lệ: tối đa 500.000đ/kỳ cho cả hai sàn — đã là trần của bậc. Trần danh mục bằng đúng trần
 * bậc nên số tiền hoàn KHÔNG đổi; chỉ để màn hình hiện "tối đa 500.000đ/kỳ" thay vì "không giới
 * hạn". Áp cho blueprint và mọi chính sách thẻ dùng mẫu này mà luật Shopee/TikTok 10% đang để
 * trống trần (chỉ điền ô trống, không đè trần user tự đặt), rồi tính lại kỳ đang mở.
 *
 * Chạy lại an toàn. down(): bỏ trần 500k vừa đặt.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const CAP = '500000.00';

    public function up(): void
    {
        $changedCards = [];
        foreach ($this->rules()->whereNull('r.max_cashback_per_category_per_period')->get(['r.id', 'p.user_card_id']) as $row) {
            DB::connection($this->connection)->table('credit_card_policy_tier_categories')->where('id', $row->id)
                ->update(['max_cashback_per_category_per_period' => self::CAP, 'updated_at' => now()]);
            if ($row->user_card_id !== null) {
                $changedCards[(int) $row->user_card_id] = true;
            }
        }

        foreach (array_keys($changedCards) as $cardId) {
            $card = UserCard::query()->find($cardId);
            if ($card !== null) {
                app(CashbackRecordService::class)->recalculateOpenPeriods($card);
            }
        }
    }

    public function down(): void
    {
        foreach ($this->rules()->where('r.max_cashback_per_category_per_period', self::CAP)->pluck('r.id') as $id) {
            DB::connection($this->connection)->table('credit_card_policy_tier_categories')->where('id', $id)
                ->update(['max_cashback_per_category_per_period' => null, 'updated_at' => now()]);
        }
    }

    /** Luật Shopee/TikTok 10% (bậc trần 500k) của blueprint + chính sách thẻ dùng mẫu MB JCB Platinum. */
    private function rules(): Builder
    {
        $db = DB::connection($this->connection);
        $templateId = PolicyTemplate::query()->system()->where('slug', 'mb-jcb-platinum')->value('id');
        $categories = $db->table('credit_card_categories')->where('scope', 'system')->whereIn('slug', ['shopee', 'tiktok'])->pluck('id');

        return $db->table('credit_card_policy_tier_categories as r')
            ->join('credit_card_policy_tiers as t', 't.id', '=', 'r.tier_id')
            ->join('credit_card_policies as p', 'p.id', '=', 't.policy_id')
            ->where('p.template_id', $templateId ?? 0)->where('p.is_locked', false)
            ->where('t.max_cashback_per_period', self::CAP)
            ->where('r.scope_type', 'category')->whereIn('r.category_id', $categories)
            ->where('r.cashback_percent', '10.000');
    }
};
