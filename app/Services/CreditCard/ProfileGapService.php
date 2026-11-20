<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Lưu ý hồ sơ" (20/11/2026): với từng mẫu thẻ hệ thống, liệt kê thông tin CÒN THIẾU để admin
 * đi tìm và điền sau. Ba nguồn:
 *   1. Kiểm tra tự động (ô dữ liệu đang NULL — theo quy ước NULL = chưa rõ, không phải 0).
 *   2. Câu trong ghi chú hồ sơ / mô tả mẫu có nhắc "chưa xác minh", "không cấu hình"…
 *   3. Ghi chú tự do `profile_todo` admin tự sửa.
 * CHỈ ĐỌC (trừ việc lưu `profile_todo` ở controller).
 */
class ProfileGapService
{
    /** Cụm từ cho biết một câu ghi chú đang nói về thông tin còn thiếu / giới hạn mô hình. */
    private const HINT_PATTERN = '/(chưa xác minh|chưa tìm thấy|chưa tìm được|chưa rõ|cần xác nhận|chưa tra|chưa có trong mcc master|không cấu hình|chưa mô phỏng|không mô phỏng)/iu';

    public function __construct(private readonly CardProductSpecsService $specs) {}

    /**
     * @return array<int, array{template: PolicyTemplate, gaps: array<int, string>, hints: array<int, string>, todo: string|null, specs: array<string, mixed>}>
     */
    public function rows(): array
    {
        $templates = PolicyTemplate::query()->system()
            ->with('applicableBank:id,name,short_name')
            ->orderBy('name')->orderBy('id')
            ->get();

        $ids = $templates->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $specs = $this->specs->forTemplates($ids);

        $profiles = PolicyMccProfile::query()
            ->with('templateLinks:id,policy_mcc_profile_id,policy_template_id')
            ->get(['id', 'policy_template_id', 'note', 'annual_fee_note']);

        $mapCounts = DB::connection('creditcard')->table('credit_card_policy_mcc_category_maps')
            ->groupBy('policy_template_id')
            ->selectRaw('policy_template_id, COUNT(*) as total')
            ->pluck('total', 'policy_template_id');

        $today = CarbonImmutable::today();
        $rows = [];

        foreach ($templates as $template) {
            $id = (int) $template->id;
            $own = $profiles->filter(fn (PolicyMccProfile $p): bool => in_array($id, $p->allTemplateIds(), true));
            $spec = $specs[$id] ?? [];

            $rows[] = [
                'template' => $template,
                'gaps' => $this->gaps($template, $spec, $own->isNotEmpty(), (int) ($mapCounts[$id] ?? 0), $today),
                'hints' => $this->hints(array_merge(
                    [(string) $template->description],
                    $own->pluck('note')->all(),
                    $own->pluck('annual_fee_note')->all(),
                )),
                'todo' => $template->profile_todo,
                'specs' => $spec,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<int, string>
     */
    private function gaps(PolicyTemplate $template, array $spec, bool $hasProfile, int $maps, CarbonImmutable $today): array
    {
        $gaps = [];

        if (! $hasProfile) {
            $gaps[] = 'Chưa có hồ sơ MCC (danh mục hoàn tiền, MCC loại trừ, phí)';
        } elseif ($maps === 0) {
            $gaps[] = 'Chưa có bảng ánh xạ MCC → danh mục (chạy credit-card:mcc-map-build)';
        }

        if (($spec['annual_fee'] ?? null) === null) {
            $gaps[] = 'Phí thường niên';
        } elseif (($spec['annual_fee_source'] ?? null) === CardProductSpecsService::SOURCE_RCGV) {
            $gaps[] = 'Phí thường niên chỉ có số từ RCGV, chưa có nguồn chính thức';
        }

        if (($spec['foreign_fee_percent'] ?? null) === null) {
            $gaps[] = 'Phí giao dịch ngoại tệ';
        }

        if (($spec['lounge_visits_per_year'] ?? null) === null) {
            $gaps[] = 'Số lượt phòng chờ sân bay';
        }

        if (($spec['online_application'] ?? null) === null) {
            $gaps[] = 'Mở thẻ online được không';
        }

        if (($spec['card_to_card_issuance'] ?? null) === null) {
            $gaps[] = 'Mở thẻ sang ngang được không';
        }

        $until = $spec['welcome_offer_until'] ?? null;
        if ($until !== null && CarbonImmutable::parse($until)->lessThan($today)) {
            $gaps[] = 'Khuyến mãi mở thẻ đã hết hạn '.CarbonImmutable::parse($until)->format('d/m/Y').' — cần cập nhật';
        }

        if ($this->missingQuota($template)) {
            $gaps[] = 'Chưa chọn danh mục "Tính hạn mức chi tiêu còn lại" (quota)';
        }

        return $gaps;
    }

    /** Chính sách mặc định có rule ưu đãi nhưng chưa tick rule nào làm quota. */
    private function missingQuota(PolicyTemplate $template): bool
    {
        $blueprint = $template->defaultBlueprint();

        if ($blueprint === null) {
            return false;
        }

        $db = DB::connection('creditcard');
        $tierIds = $db->table('credit_card_policy_tiers')->where('policy_id', $blueprint->id)->pluck('id');
        $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tierIds)
            ->where(fn ($q) => $q->whereNotNull('category_id')->orWhereNotNull('combo_id'))
            ->where('cashback_percent', '>', 0)
            ->get(['is_quota_category']);

        return $rules->isNotEmpty() && ! $rules->contains(fn ($r): bool => (bool) $r->is_quota_category);
    }

    /**
     * Các câu (không trùng) trong ghi chú có nhắc thông tin còn thiếu.
     *
     * @param  array<int, string|null>  $texts
     * @return array<int, string>
     */
    private function hints(array $texts): array
    {
        $found = [];

        foreach ($texts as $text) {
            foreach (preg_split('/(?<=[.;])\s+/u', trim((string) $text)) ?: [] as $sentence) {
                $sentence = trim($sentence);

                if ($sentence !== '' && preg_match(self::HINT_PATTERN, $sentence) === 1) {
                    $found[$sentence] = true;
                }
            }
        }

        return array_keys($found);
    }
}
