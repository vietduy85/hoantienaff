<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\Rcgv\RcgvFeeParser;
use App\Services\CreditCard\Rcgv\RcgvTemplateMatcher;
use Illuminate\Support\Collection;

/**
 * Gợi ý "Phí thường niên" + "Chi tiêu cần đạt (để miễn phí)" cho một mẫu chính sách hệ thống.
 *
 * Thứ tự nguồn, TỪNG TRƯỜNG riêng:
 *   1. Hồ sơ MCC chính thức của mẫu (admin nhập từ tài liệu ngân hàng):
 *      `annual_fee_primary`, `annual_spend_for_annual_fee_waiver`.
 *   2. Bài RCGV ghép đúng tên mẫu (chỉ khi nguồn 1 trống).
 * Nhiều hồ sơ/bài cho số khác nhau ⇒ để trống. Chỉ là GỢI Ý: user sửa được, không
 * tham gia tính hoàn tiền.
 */
class AnnualFeeSuggestionService
{
    public const SOURCE_OFFICIAL = 'official';

    public const SOURCE_RCGV = 'rcgv';

    public function __construct(private RcgvTemplateMatcher $matcher) {}

    /**
     * @param  Collection<int, PolicyTemplate>  $templates
     * @return array<int, array{annual_fee: string|null, annual_fee_source: string|null, annual_fee_waiver_spend: string|null, waiver_source: string|null}>
     */
    public function forTemplates(Collection $templates): array
    {
        $system = $templates->filter(fn (PolicyTemplate $t) => $t->isSystemScope());
        if ($system->isEmpty()) {
            return [];
        }

        $official = $this->officialValues($system->pluck('id')->all());

        $out = [];
        foreach ($system as $template) {
            $fee = $official[$template->id]['annual_fee'] ?? null;
            $waiver = $official[$template->id]['annual_fee_waiver_spend'] ?? null;
            $feeSource = $fee !== null ? self::SOURCE_OFFICIAL : null;
            $waiverSource = $waiver !== null ? self::SOURCE_OFFICIAL : null;

            if ($fee === null || $waiver === null) {
                $rcgv = $this->rcgvValues((string) $template->name);
                if ($fee === null && $rcgv['annual_fee'] !== null) {
                    [$fee, $feeSource] = [(string) $rcgv['annual_fee'], self::SOURCE_RCGV];
                }
                if ($waiver === null && $rcgv['annual_fee_waiver_spend'] !== null) {
                    [$waiver, $waiverSource] = [(string) $rcgv['annual_fee_waiver_spend'], self::SOURCE_RCGV];
                }
            }

            if ($fee !== null || $waiver !== null) {
                $out[$template->id] = [
                    'annual_fee' => $fee,
                    'annual_fee_source' => $feeSource,
                    'annual_fee_waiver_spend' => $waiver,
                    'waiver_source' => $waiverSource,
                ];
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $templateIds
     * @return array<int, array{annual_fee: string|null, annual_fee_waiver_spend: string|null}>
     */
    public function officialValues(array $templateIds): array
    {
        $profiles = PolicyMccProfile::query()
            ->with('templateLinks:id,policy_mcc_profile_id,policy_template_id')
            ->where(fn ($q) => $q->whereIn('policy_template_id', $templateIds)
                ->orWhereHas('templateLinks', fn ($l) => $l->whereIn('policy_template_id', $templateIds)))
            ->get(['id', 'policy_template_id', 'annual_fee_primary', 'annual_spend_for_annual_fee_waiver']);

        $collected = [];
        foreach ($profiles as $profile) {
            foreach (array_intersect($profile->allTemplateIds(), $templateIds) as $templateId) {
                $collected[$templateId]['annual_fee'][] = $profile->annual_fee_primary;
                $collected[$templateId]['annual_fee_waiver_spend'][] = $profile->annual_spend_for_annual_fee_waiver;
            }
        }

        $out = [];
        foreach ($collected as $templateId => $fields) {
            foreach ($fields as $field => $values) {
                $distinct = array_values(array_unique(array_map(
                    fn ($v) => $this->plain((string) $v),
                    array_filter($values, fn ($v) => $v !== null && (float) $v > 0)
                )));
                $out[$templateId][$field] = count($distinct) === 1 ? $distinct[0] : null;
            }
        }

        return $out;
    }

    /** @return array{annual_fee: int|null, annual_fee_waiver_spend: int|null} */
    public function rcgvValues(string $templateName): array
    {
        $fees = [];
        $waivers = [];
        foreach ($this->matcher->match($templateName) as $page) {
            $r = RcgvFeeParser::fromParsedCard((array) $page->parsed);
            $fees[] = $r['fee_conflict'] ? 'conflict' : $r['annual_fee'];
            $waivers[] = $r['annual_fee_waiver_spend'];
        }

        $fees = array_values(array_unique(array_filter($fees, fn ($v) => $v !== null)));
        $waivers = array_values(array_unique(array_filter($waivers)));

        return [
            'annual_fee' => count($fees) === 1 && $fees[0] !== 'conflict' ? (int) $fees[0] : null,
            'annual_fee_waiver_spend' => count($waivers) === 1 ? (int) $waivers[0] : null,
        ];
    }

    /** "499000.00" ⇒ "499000" (giữ dạng chuỗi số nguyên, không qua float). */
    private function plain(string $decimal): string
    {
        // Chỉ bỏ phần thập phân toàn số 0 ("500000.00" ⇒ "500000"), không đụng phần nguyên.
        return (string) preg_replace('/\.0+$/', '', $decimal);
    }
}
