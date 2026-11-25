<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileDocument;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trang "Hồ sơ thẻ" (22/11/2026): đối chiếu LUẬT đang áp (blueprint mặc định của mẫu) với HỒ SƠ
 * MCC (dòng "được hoàn" + tỷ lệ/trần ở "Tra cứu MCC"), tài liệu nguồn và thẻ người dùng.
 *
 * Quy tắc "Lệch" (tránh cảnh báo giả đã gặp khi rà 21/11/2026):
 *   - Một dòng hồ sơ chỉ "Lệch" khi KHÔNG có tỷ lệ nào của dòng trùng tỷ lệ luật của danh mục
 *     tương ứng (hồ sơ dùng chung nhiều hạng, ưu đãi có thời hạn… vẫn có ít nhất một mức trùng),
 *     hoặc KHÔNG có trần nào trùng trần của luật (trần danh mục, trần giao dịch, trần bậc).
 *   - Dòng "khác/còn lại" so với mức "chi tiêu khác" (fallback) của luật.
 *   - Danh mục của một dòng: mọi danh mục mà ánh xạ MCC gắn cho dòng (kể cả danh mục phụ) →
 *     danh mục chính của mã → kênh online/nước ngoài → tên dòng. Dòng theo đơn vị (vd "Đối tác
 *     Shinhan 5%") ghép với danh mục có luật CÙNG tỷ lệ chưa dòng nào phủ.
 *   - "Cần xem" (22/11/2026, chỉ danh mục hoàn TRÊN 2%): luật có mà hồ sơ không có; hồ sơ có
 *     mà luật không có; hồ sơ chưa có dòng được hoàn nào.
 *   - Không tính: nhóm tự chọn (mẫu chỉ đặt nhóm mặc định), phần mô tả mẫu ghi "không cấu
 *     hình", dòng chỉ ghi trần riêng, mức nền theo kênh ≤ 2%.
 * CHỈ ĐỌC.
 */
class CardProfileAuditService
{
    public const MATCH = 'match';

    public const MISMATCH = 'mismatch';

    public const UNCHECKED = 'unchecked';

    public const REVIEW = 'review';

    /** @var array<int, string> */
    private array $names = [];

    /** @var array<int, array<int, int>> combo_id ⇒ category ids */
    private array $comboItems = [];

    /** @var array<string, int> */
    private array $slugIds = [];

    /** "Cần xem" chỉ xét danh mục hoàn TRÊN mức này (%) — quản trị chốt 22/11/2026. */
    public const REVIEW_MIN_PERCENT = 2.0;

    /** Dòng hồ sơ hoàn theo KÊNH (không theo MCC) ⇒ luật xấp xỉ bằng nhóm danh mục này. */
    private const CHANNEL_SLUGS = [
        'foreign_online' => ['chi-tieu-nuoc-ngoai'],
        'foreign' => ['chi-tieu-nuoc-ngoai', 'chi-tieu-nuoc-ngoai-offline'],
        'online' => ['mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'shopee', 'tiki', 'lazada', 'tiktok', 'ung-dung-so-dich-vu-giai-tri', 'chi-tieu-nuoc-ngoai'],
    ];

    /** Mô tả mẫu cho biết User tự chọn nhóm (mẫu chỉ đặt nhóm mặc định). */
    private const CHOICE_PATTERN = '/(chọn|đăng ký)\s+(1|một|1[–-]3)\s+trong|tự chọn|đã chọn|nhóm được chọn|danh mục tự chọn|DMCT/iu';

    /**
     * @param  Collection<int, PolicyTemplate>  $templates
     * @return array<int, array{blueprint: PolicyVersion|null, profile: PolicyMccProfile|null, compare: array<int, array<string, mixed>>, mismatches: int, documents: Collection<int, PolicyMccProfileDocument>, active_documents: Collection<int, PolicyMccProfileDocument>, active_document: PolicyMccProfileDocument|null, source_document: PolicyMccProfileDocument|null, stale_source: bool, cards_total: int, cards_match: int}>
     */
    public function forTemplates(Collection $templates): array
    {
        $db = DB::connection('creditcard');
        $this->names = $db->table('credit_card_categories')->pluck('name', 'id')->map(fn ($n): string => (string) $n)->all();
        $this->comboItems = $db->table('credit_card_category_combo_items')->get(['combo_id', 'category_id'])
            ->groupBy('combo_id')->map(fn ($g) => $g->pluck('category_id')->map(fn ($i): int => (int) $i)->all())->all();

        $ids = $templates->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $blueprints = [];
        foreach ($templates as $template) {
            $blueprints[(int) $template->id] = $template->defaultBlueprint();
        }

        // Chính sách hiện tại của thẻ người dùng theo mẫu.
        $cardPolicies = $db->table('credit_card_user_cards as c')
            ->join('credit_card_policies as p', 'p.id', '=', 'c.current_policy_id')
            ->whereIn('p.template_id', $ids)
            ->whereNull('c.deleted_at')
            ->get(['p.id', 'p.template_id']);

        $policyIds = collect($blueprints)->filter()->pluck('id')->merge($cardPolicies->pluck('id'))->map(fn ($i): int => (int) $i)->unique()->values()->all();
        $tiers = $db->table('credit_card_policy_tiers')->whereIn('policy_id', $policyIds)->orderBy('min_total_spend')->get();
        $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tiers->pluck('id'))->where('is_enabled', true)->get()->groupBy('tier_id');
        $tiersByPolicy = $tiers->groupBy('policy_id');

        $profiles = PolicyMccProfile::query()
            ->with(['includedRows.codes', 'includedRows.benefits', 'documents', 'templateLinks:id,policy_mcc_profile_id,policy_template_id'])
            ->get();
        $allMaps = $db->table('credit_card_policy_mcc_category_maps')->whereIn('policy_template_id', $ids)
            ->get(['policy_template_id', 'mcc', 'category_id', 'is_primary', 'policy_mcc_row_id'])->groupBy('policy_template_id');
        $maps = $allMaps->map(fn ($g) => $g->where('is_primary', true));
        $this->slugIds = $db->table('credit_card_categories')->where('scope', 'system')->pluck('id', 'slug')->map(fn ($i): int => (int) $i)->all();
        $sourceDocIds = collect($blueprints)->filter()->pluck('source_document_id')->filter()->all();
        $sourceDocs = PolicyMccProfileDocument::query()->whereIn('id', $sourceDocIds)->get()->keyBy('id');

        $today = CarbonImmutable::today();
        $out = [];

        foreach ($templates as $template) {
            $id = (int) $template->id;
            $blueprint = $blueprints[$id];
            $profile = $profiles->first(fn (PolicyMccProfile $p): bool => in_array($id, $p->allTemplateIds(), true));
            $ruleRows = $blueprint ? $this->ruleRows($tiersByPolicy->get($blueprint->id, collect()), $rules) : ['rules' => [], 'fallback' => []];
            $primary = ($maps[$id] ?? collect())->mapWithKeys(fn ($m) => [(string) $m->mcc => (int) $m->category_id])->all();
            // Mọi danh mục mà ánh xạ MCC gắn cho TỪNG dòng hồ sơ (kể cả danh mục phụ: dòng TMĐT ⇒ Shopee/Lazada/TikTok).
            $byRow = ($allMaps[$id] ?? collect())->whereNotNull('policy_mcc_row_id')->groupBy('policy_mcc_row_id')
                ->map(fn ($g) => $g->pluck('category_id')->map(fn ($c): int => (int) $c)->unique()->values()->all())->all();
            $compare = $profile ? $this->compare($profile, $ruleRows, $primary, $byRow, (string) $template->description, count($profile->allTemplateIds()) > 1) : [];

            $documents = $profile ? $profile->documents->sortByDesc(fn ($d) => [$d->doc_status === PolicyMccProfileDocument::STATUS_ACTIVE ? 1 : 0, $d->issued_at?->timestamp ?? 0, $d->id])->values() : collect();
            // Một mẫu có thể có NHIỀU tài liệu đang áp dụng (thể lệ, danh sách MCC, biểu phí…).
            $actives = $documents->filter(fn ($d): bool => $d->doc_status === PolicyMccProfileDocument::STATUS_ACTIVE)->values();
            $stale = $actives->isNotEmpty()
                ? $actives->contains(fn ($d): bool => $d->effective_to !== null && $d->effective_to->lessThan($today))
                : ($documents->isNotEmpty() && $documents->every(fn ($d): bool => $d->doc_status === PolicyMccProfileDocument::STATUS_SUPERSEDED));

            $ref = $blueprint ? $this->signature($tiersByPolicy->get($blueprint->id, collect()), $rules) : null;
            $own = $cardPolicies->where('template_id', $id);

            $out[$id] = [
                'blueprint' => $blueprint,
                'profile' => $profile,
                'compare' => $compare,
                'mismatches' => collect($compare)->where('result', self::MISMATCH)->count(),
                'documents' => $documents,
                'active_documents' => $actives,
                'active_document' => $actives->first(),
                'source_document' => $blueprint && $blueprint->source_document_id ? ($sourceDocs[$blueprint->source_document_id] ?? null) : null,
                'stale_source' => $stale,
                'cards_total' => $own->count(),
                'cards_match' => $ref === null ? 0 : $own->filter(fn ($p): bool => $this->signature($tiersByPolicy->get($p->id, collect()), $rules) === $ref)->count(),
            ];
        }

        return $out;
    }

    /**
     * @return array{rules: array<int, array<string, mixed>>, fallback: array<int, float>}
     */
    private function ruleRows(Collection $tiers, Collection $rules): array
    {
        $out = ['rules' => [], 'fallback' => []];

        foreach ($tiers as $tier) {
            foreach ($rules->get($tier->id, collect()) as $r) {
                if ($r->scope_type === 'other') {
                    $out['fallback'][] = (float) $r->cashback_percent;

                    continue;
                }

                foreach ($r->combo_id ? ($this->comboItems[$r->combo_id] ?? []) : [(int) $r->category_id] as $cat) {
                    $out['rules'][] = [
                        'cat' => $cat, 'group' => $r->combo_id ? 'combo'.$r->combo_id : 'cat'.$cat,
                        'pct' => (float) $r->cashback_percent, 'from' => (float) $r->spend_from,
                        'cap_cat' => $r->max_cashback_per_category_per_period === null ? null : (float) $r->max_cashback_per_category_per_period,
                        'cap_tx' => $r->max_cashback_per_transaction === null ? null : (float) $r->max_cashback_per_transaction,
                        'tier_cap' => $tier->max_cashback_per_period === null ? null : (float) $tier->max_cashback_per_period,
                        'tier_min' => (float) $tier->min_total_spend,
                    ];
                }
            }
        }

        $out['fallback'] = array_values(array_unique($out['fallback']));

        return $out;
    }

    /**
     * @param  array{rules: array<int, array<string, mixed>>, fallback: array<int, float>}  $ruleRows
     * @param  array<string, int>  $primary
     * @return array<int, array<string, mixed>>
     */
    private function compare(PolicyMccProfile $profile, array $ruleRows, array $primary, array $byRow = [], string $description = '', bool $sharedProfile = false): array
    {
        $rules = collect($ruleRows['rules']);
        $fallbackMax = $ruleRows['fallback'] === [] ? 0.0 : max($ruleRows['fallback']);
        $rewardCats = $rules->filter(fn ($r): bool => $r['pct'] > $fallbackMax)->pluck('cat')->unique()->values()->all();
        $reviewFloor = max(self::REVIEW_MIN_PERCENT, $fallbackMax);
        // Mẫu "chọn nhóm": hồ sơ liệt kê mọi nhóm, luật chỉ đặt nhóm mặc định ⇒ nhóm khác không phải thiếu luật.
        $choice = $sharedProfile || preg_match(self::CHOICE_PATTERN, $description) === 1;
        $notConfigured = $this->notConfiguredText($description);
        $covered = [];
        $out = [];
        $rewardRows = 0;
        /** @var array<int, array{0: int, 1: array<int, float>}> dòng theo merchant/kênh chưa ghép được danh mục */
        $pending = [];

        foreach ($profile->includedRows as $row) {
            $codes = $row->codes->pluck('mcc')->map(fn ($m): string => (string) $m)->all();
            $bens = $row->benefits->sortBy('tier_order');
            $pcts = $bens->pluck('cashback_percent')->filter(fn ($v) => $v !== null)->map(fn ($v): float => (float) $v)->unique()->values()->all();
            $caps = $bens->pluck('cap_amount')->filter(fn ($v) => $v !== null)->map(fn ($v): float => (float) $v)->unique()->values()->all();
            $docText = $bens->isEmpty() ? ((string) $row->description ?: '—') : $bens->map(fn ($b): string => $this->benefitText($b))->implode(' / ');
            $base = $this->isBaseRow((string) $row->category_name);

            $line = [
                'category' => (string) $row->category_name,
                'mcc' => $codes === [] ? 'không theo mã MCC' : (count($codes) <= 4 ? implode(', ', $codes) : implode(', ', array_slice($codes, 0, 3)).'… ('.count($codes).' mã)'),
                'doc' => $docText,
                'rule' => '—',
                'result' => self::UNCHECKED,
                'note' => '',
            ];

            if ($base) {
                $line['rule'] = $ruleRows['fallback'] === [] ? '—' : 'Chi tiêu khác '.implode(' / ', array_map(fn ($p) => $this->pct($p), $ruleRows['fallback']));
                if ($pcts !== [] && $ruleRows['fallback'] !== []) {
                    $hit = array_intersect($this->keys($pcts), $this->keys($ruleRows['fallback'])) !== [];
                    $line['result'] = $hit ? self::MATCH : self::MISMATCH;
                    $line['note'] = $hit ? '' : 'Mức "chi tiêu khác" của luật khác hồ sơ.';
                }
                $out[] = $line;

                continue;
            }

            $rowMax = $pcts === [] ? 0.0 : max($pcts);
            $rewardRows++;
            $inReward = fn (array $ids): array => array_values(array_intersect(array_unique($ids), $rewardCats));

            // Danh mục của dòng: ánh xạ MCC theo dòng (mọi danh mục) → danh mục chính của mã → kênh
            // (chỉ dòng không theo mã MCC) → tên.
            // Cộng thêm danh mục chính của từng mã: ánh xạ admin riêng cho thẻ (không gắn dòng),
            // ví dụ Cake Freedom 5262 ⇒ Shopee trong dòng "Hoàn tiền cố định".
            $cats = $inReward(array_merge($byRow[$row->id] ?? [], array_filter(array_map(fn ($m) => $primary[$m] ?? null, $codes))));
            $byChannel = false;
            if ($cats === []) {
                // Dòng có mã MCC chỉ xét kênh theo TÊN dòng ("Ăn uống ở nước ngoài"), không theo mô tả.
                $cats = $inReward($this->channelCats($codes === [] ? (string) $row->category_name.' '.$row->description : (string) $row->category_name));
                $byChannel = $cats !== [];
            }
            if ($cats === []) {
                $cats = $this->catsByName((string) $row->category_name, $rewardCats);
            }

            // Dòng chỉ ghi trần riêng (không có tỷ lệ) ⇒ không đối chiếu.
            if ($pcts === [] && $bens->isNotEmpty() && $bens->every(fn ($b) => $b->rate_label === null || $b->rate_label === '')) {
                $line['note'] = 'Dòng chỉ ghi trần riêng, không có tỷ lệ — không đối chiếu.';
                $out[] = $line;

                continue;
            }

            // Dòng theo kênh có mức thấp ("trực tuyến khác 0,3%") không trùng nhóm kênh của luật ⇒ mức nền, không lệch.
            if ($byChannel && $pcts !== [] && array_intersect($this->keys($pcts), $this->keys($rules->filter(fn ($r) => in_array($r['cat'], $cats, true))->pluck('pct')->all())) === []) {
                $cats = [];
            }

            if ($cats === [] && $codes === [] && $rowMax > $fallbackMax) {
                $pending[] = [count($out), $pcts];
            }

            if ($cats === []) {
                $name = Str::lower(Str::ascii((string) $row->category_name));
                $documented = $notConfigured !== '' && collect(preg_split('/[(),:;–-]+/', $name))
                    ->map(fn ($p) => trim((string) $p))->filter(fn ($p) => mb_strlen($p) >= 5)
                    ->contains(fn ($p) => str_contains($notConfigured, $p));

                if ($choice) {
                    $line['note'] = 'Nhóm tự chọn — luật mẫu đặt nhóm mặc định, User chỉnh trên thẻ.';
                } elseif ($documented) {
                    $line['note'] = 'Mẫu ghi rõ phần này không cấu hình.';
                } elseif ($rowMax > $reviewFloor) {
                    $line['result'] = self::REVIEW;
                    $line['note'] = 'Hồ sơ hoàn '.$this->pct($rowMax).' nhưng luật chưa có danh mục tương ứng.';
                } else {
                    $line['note'] = $codes === []
                        ? 'Hoàn theo kênh/merchant — không đối chiếu tự động.'
                        : 'Mã MCC của dòng chưa ứng với danh mục nào có luật.';
                }
                $out[] = $line;

                continue;
            }

            foreach ($cats as $c) {
                $covered[$c] = true;
            }
            $cand = $rules->filter(fn ($r): bool => in_array($r['cat'], $cats, true));
            $line['rule'] = $this->ruleText($cand);
            $notes = [];

            if ($pcts !== []) {
                if (array_intersect($this->keys($pcts), $this->keys($cand->pluck('pct')->all())) === []) {
                    $notes[] = 'Tỷ lệ hồ sơ '.implode('/', array_map(fn ($p) => $this->pct($p), $pcts)).' không trùng luật.';
                }
            }

            if ($caps !== []) {
                $ruleCaps = $cand->flatMap(fn ($r) => [$r['cap_cat'], $r['cap_tx'], $r['tier_cap']])->filter(fn ($v) => $v !== null && $v > 0)->all();
                if (array_intersect($this->keys($caps), $this->keys($ruleCaps)) === []) {
                    $notes[] = 'Trần hồ sơ '.implode('/', array_map(fn ($v) => $this->money($v), $caps)).' không trùng trần của luật.';
                }
            }

            $line['result'] = $notes === [] ? self::MATCH : self::MISMATCH;
            $line['note'] = implode(' ', $notes);
            $out[] = $line;
        }

        // Dòng theo merchant ("Đối tác Shinhan 5%") ghép với danh mục có luật cùng tỷ lệ mà chưa dòng nào phủ.
        foreach ($pending as [$index, $rowPcts]) {
            $match = $rules->first(fn ($r): bool => ! isset($covered[$r['cat']]) && in_array($this->keys([$r['pct']])[0], $this->keys($rowPcts), true));
            if ($match === null) {
                continue;
            }
            $covered[$match['cat']] = true;
            $out[$index]['rule'] = $this->ruleText($rules->where('cat', $match['cat']));
            $out[$index]['result'] = self::MATCH;
            $out[$index]['note'] = 'Dòng theo đơn vị/kênh — ghép với "'.($this->names[$match['cat']] ?? '#'.$match['cat']).'" cùng tỷ lệ.';
        }

        // Combo: một danh mục thành viên đã có dòng hồ sơ ⇒ coi cả nhóm đã có (tránh "Cần xem" giả).
        foreach ($rules->groupBy('group') as $members) {
            if ($members->contains(fn ($r): bool => isset($covered[$r['cat']]))) {
                foreach ($members as $r) {
                    $covered[$r['cat']] = true;
                }
            }
        }

        if ($rewardRows === 0 && $rewardCats !== []) {
            $out[] = [
                'category' => '— (hồ sơ trống)',
                'mcc' => '—',
                'doc' => '— (hồ sơ chưa có dòng được hoàn nào)',
                'rule' => $this->ruleText($rules->filter(fn ($r): bool => in_array($r['cat'], $rewardCats, true))),
                'result' => self::REVIEW,
                'note' => 'Hồ sơ chưa có dòng được hoàn — bổ sung theo thể lệ.',
            ];

            return $out;
        }

        foreach ($rewardCats as $c) {
            $cand = $rules->where('cat', $c);
            // "Cần xem" chỉ cho danh mục hoàn trên 2%.
            if (isset($covered[$c]) || $cand->max('pct') <= $reviewFloor) {
                continue;
            }
            $out[] = [
                'category' => $this->names[$c] ?? ('#'.$c),
                'mcc' => '—',
                'doc' => '— (hồ sơ không có dòng tương ứng)',
                'rule' => $this->ruleText($cand),
                'result' => self::REVIEW,
                'note' => 'Luật hoàn '.$this->pct((float) $cand->max('pct')).' cho danh mục này nhưng hồ sơ không có — kiểm tra lại thể lệ.',
            ];
        }

        return $out;
    }

    /**
     * Danh mục ứng với dòng hoàn theo kênh (online / nước ngoài), theo tên + mô tả dòng.
     *
     * @return array<int, int>
     */
    private function channelCats(string $text): array
    {
        $online = preg_match('/(trực tuyến|online|thương mại điện tử)/iu', $text) === 1;
        $foreign = preg_match('/(nước ngoài|quốc tế|ngoại tệ)/iu', $text) === 1;
        $key = $online && $foreign ? 'foreign_online' : ($foreign ? 'foreign' : ($online ? 'online' : null));

        return $key === null ? [] : array_values(array_filter(array_map(fn (string $s) => $this->slugIds[$s] ?? null, self::CHANNEL_SLUGS[$key])));
    }

    /** Các câu trong mô tả mẫu có "không cấu hình / không mô hình" (ascii, chữ thường). */
    private function notConfiguredText(string $description): string
    {
        $sentences = preg_split('/(?<=[.;])\s+/u', $description) ?: [];

        return Str::lower(Str::ascii(implode(' ', array_filter($sentences, fn ($s) => preg_match('/(không|chưa) (cấu hình|mô hình)/iu', (string) $s) === 1))));
    }

    private function isBaseRow(string $name): bool
    {
        return preg_match('/^(khác|chi tiêu khác|giao dịch khác|mọi )(\s|$)|còn lại/iu', $name) === 1
            && preg_match('/(trực tuyến|online)/iu', $name) !== 1;
    }

    /**
     * @param  array<int, int>  $rewardCats
     * @return array<int, int>
     */
    private function catsByName(string $rowName, array $rewardCats): array
    {
        $row = Str::lower(Str::ascii($rowName));

        return array_values(array_filter($rewardCats, function (int $c) use ($row): bool {
            $name = Str::lower(Str::ascii(trim(explode('&', $this->names[$c] ?? '')[0])));

            return $name !== '' && mb_strlen($name) >= 4 && str_contains($row, $name);
        }));
    }

    private function ruleText(Collection $cand): string
    {
        return $cand->groupBy('cat')->map(function (Collection $rs, $cat): string {
            $parts = $rs->map(function ($r): string {
                $t = $this->pct($r['pct']);
                if ($r['from'] > 0) {
                    $t .= ' khi DM ≥ '.$this->money($r['from']);
                }
                if ($r['cap_cat']) {
                    $t .= ', trần '.$this->money($r['cap_cat']);
                } elseif ($r['tier_cap']) {
                    $t .= ' (trần bậc '.$this->money($r['tier_cap']).')';
                }
                if ($r['tier_min'] > 0) {
                    $t .= ' · bậc từ '.$this->money($r['tier_min']);
                }

                return $t;
            })->unique()->implode(' / ');

            return ($this->names[$cat] ?? '#'.$cat).' '.$parts;
        })->implode('; ');
    }

    private function benefitText(object $b): string
    {
        $t = $b->cashback_percent !== null ? $this->pct((float) $b->cashback_percent) : (string) $b->rate_label;
        if ($b->min_spend) {
            $t .= ' (từ '.$this->money((float) $b->min_spend).')';
        }
        if ($b->cap_amount) {
            $t .= ', tối đa '.$this->money((float) $b->cap_amount).($b->cap_period ? '/'.$b->cap_period : '');
        }

        return $t;
    }

    /**
     * Chữ ký luật để so thẻ người dùng với mẫu (bậc + rule, combo so theo tập danh mục).
     *
     * @return array<int, mixed>
     */
    private function signature(Collection $tiers, Collection $rules): array
    {
        return $tiers->map(fn ($t): array => [
            (float) $t->min_total_spend, $t->max_total_spend === null ? null : (float) $t->max_total_spend, (float) $t->max_cashback_per_period,
            $rules->get($t->id, collect())->map(fn ($r): string => implode(':', [
                $r->scope_type, (int) $r->category_id, $r->combo_id ? implode(',', collect($this->comboItems[$r->combo_id] ?? [])->sort()->all()) : '',
                (float) $r->cashback_percent, (float) $r->spend_from, $r->spend_to === null ? '' : (float) $r->spend_to,
                (float) $r->max_cashback_per_category_per_period, (float) $r->max_cashback_per_transaction, (float) $r->min_transaction_amount,
            ]))->sort()->values()->all(),
        ])->values()->all();
    }

    /**
     * @param  array<int, float|int|string|null>  $values
     * @return array<int, string>
     */
    private function keys(array $values): array
    {
        return array_values(array_unique(array_map(fn ($v): string => number_format((float) $v, 3, '.', ''), $values)));
    }

    private function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, ',', ''), '0'), ',').'%';
    }

    private function money(float $v): string
    {
        return number_format($v, 0, ',', '.').'đ';
    }
}
