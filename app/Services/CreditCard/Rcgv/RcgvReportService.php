<?php

namespace App\Services\CreditCard\Rcgv;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileRow;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\RcgvPage;
use App\Services\CreditCard\AnnualFeeSuggestionService;

/**
 * Báo cáo đối chiếu RCGV ↔ dữ liệu của mình (chỉ đọc, cho admin):
 *  - Mẫu hệ thống chưa ghép được bài RCGV.
 *  - Bài thẻ RCGV chưa có mẫu tương ứng (thẻ mình còn thiếu).
 *  - MCC: RCGV nêu được hoàn nhưng hồ sơ mình chưa có / hồ sơ mình đang LOẠI TRỪ.
 *  - Phí thường niên: chính thức khác RCGV; bài RCGV tự mâu thuẫn.
 *  - Bài RCGV vừa thay đổi so với lần quét trước (nên xem lại chính sách).
 */
class RcgvReportService
{
    public function __construct(
        private RcgvTemplateMatcher $matcher,
        private AnnualFeeSuggestionService $fees,
    ) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $templates = PolicyTemplate::query()->where('scope', 'system')->where('is_active', true)->orderBy('name')->get();
        $official = $this->fees->officialValues($templates->pluck('id')->all());

        $matchedPageIds = [];
        $unmatchedTemplates = [];
        $mccGaps = [];
        $feeDiffs = [];
        $changed = [];

        foreach ($templates as $template) {
            $pages = $this->matcher->match((string) $template->name);
            if ($pages === []) {
                $unmatchedTemplates[] = $template->name;

                continue;
            }

            $rcgvCodes = [];
            foreach ($pages as $page) {
                $matchedPageIds[$page->id] = true;
                $rcgvCodes = array_merge($rcgvCodes, (array) ($page->parsed['mcc_codes'] ?? []));
                if ($page->status === RcgvPage::STATUS_CHANGED) {
                    $changed[] = ['template' => $template->name, 'url' => $page->url, 'modified' => $page->source_modified_at];
                }
            }
            $rcgvCodes = array_values(array_unique($rcgvCodes));

            // MCC
            if ($rcgvCodes !== []) {
                $included = [];
                $excluded = [];
                foreach (PolicyMccProfile::query()->forTemplate($template->id)->get() as $profile) {
                    $included = array_merge($included, $profile->codeList(PolicyMccProfileRow::TYPE_INCLUDED)->all());
                    $excluded = array_merge($excluded, $profile->codeList(PolicyMccProfileRow::TYPE_EXCLUDED)->all());
                }
                $conflict = array_values(array_intersect($rcgvCodes, $excluded));
                $missing = array_values(array_diff($rcgvCodes, $included, $excluded));
                if ($conflict !== [] || $missing !== []) {
                    $mccGaps[] = [
                        'template' => $template->name, 'url' => $pages[0]->url,
                        'has_profile' => $included !== [] || $excluded !== [],
                        'missing' => $missing, 'conflict' => $conflict,
                    ];
                }
            }

            // Phí
            $rcgv = $this->fees->rcgvValues((string) $template->name);
            $conflictInPage = collect($pages)->contains(fn ($p) => RcgvFeeParser::fromParsedCard((array) $p->parsed)['fee_conflict']);
            $off = $official[$template->id]['annual_fee'] ?? null;
            if ($conflictInPage || ($off !== null && $rcgv['annual_fee'] !== null && (int) $off !== $rcgv['annual_fee'])) {
                $feeDiffs[] = [
                    'template' => $template->name, 'url' => $pages[0]->url,
                    'official' => $off, 'rcgv' => $rcgv['annual_fee'],
                    'rcgv_raw' => $pages[0]->parsed['specs']['Phí thường niên'] ?? ($pages[0]->parsed['facts']['Phí thường niên'] ?? null),
                    'fee_sentence' => $pages[0]->parsed['fee_sentence'] ?? null,
                    'conflict_in_page' => $conflictInPage,
                ];
            }
        }

        $missingCards = $this->matcher->cardPages()
            ->reject(fn ($p) => isset($matchedPageIds[$p->id]))
            ->map(fn ($p) => [
                'title' => $p->title ?: $p->slug,
                'url' => $p->url,
                'bank' => $p->parsed['facts']['Ngân hàng'] ?? ($p->parsed['facts']['Ngân hàng phát hành'] ?? null),
                'fee' => $p->parsed['specs']['Phí thường niên'] ?? null,
            ])
            ->sortBy('title')
            ->values()
            ->all();

        return [
            'templates_total' => $templates->count(),
            'templates_matched' => $templates->count() - count($unmatchedTemplates),
            'unmatched_templates' => $unmatchedTemplates,
            'missing_cards' => $missingCards,
            'mcc_gaps' => $mccGaps,
            'fee_diffs' => $feeDiffs,
            'changed' => $changed,
        ];
    }
}
