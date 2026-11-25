<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sinh bảng ánh xạ MCC → danh mục cho MẪU chính sách từ HỒ SƠ MCC (19/11/2026).
 *
 *   Dòng loại trừ:
 *     nhắc "chi tiêu tối thiểu"/"doanh số"       ⇒ "Chi tiêu không tính doanh số"
 *     phạm vi hẹp ("khi hoàn tiền tại", "ngoại trừ") ⇒ BỎ QUA (MCC không phân biệt được)
 *     còn lại ("không hoàn tiền", rút tiền…)      ⇒ "Chi tiêu không hoàn tiền"
 *   Dòng được hoàn:
 *     dòng mức cơ bản ("khác", "còn lại")         ⇒ bỏ qua (MCC ngoài bảng = Chi tiêu khác)
 *     tên dòng khớp từ điển đồng nghĩa với danh mục CÓ RULE trong chính sách ⇒ danh mục đó
 *     không khớp ⇒ từng mã theo danh mục mặc định của MCC, nếu danh mục đó có rule
 *     danh mục nằm trong combo của chính sách ⇒ ánh xạ cả các danh mục cùng combo
 *     (danh mục khớp là dòng chính), để user chọn Shopee trong combo TMĐT không bị đổi.
 *
 * Chạy lại an toàn: chỉ thay các dòng `source = profile`, giữ nguyên dòng admin thêm tay.
 */
class PolicyMccCategoryMapBuilder
{
    /** Cụm từ (ascii, chữ thường) → slug danh mục hệ thống. */
    private const ALIASES = [
        'an uong' => ['am-thuc-an-uong'], 'am thuc' => ['am-thuc-an-uong'], 'nha hang' => ['am-thuc-an-uong'],
        'food' => ['am-thuc-an-uong'],
        'sieu thi' => ['sieu-thi-tien-loi'], 'bach hoa' => ['bach-hoa-tong-hop'], 'thuc pham' => ['sieu-thi-tien-loi'],
        'tien loi' => ['cua-hang-tien-loi'],
        'di chuyen' => ['goi-xe-di-chuyen'], 'grab' => ['goi-xe-di-chuyen'], 'taxi' => ['goi-xe-di-chuyen'],
        'limousine' => ['goi-xe-di-chuyen'],
        'du lich' => ['ve-may-bay-du-lich'], 've may bay' => ['ve-may-bay-du-lich'], 'hang khong' => ['ve-may-bay-du-lich'],
        'travel' => ['ve-may-bay-du-lich'],
        'khach san' => ['khach-san-luu-tru'],
        'bao hiem' => ['bao-hiem'],
        'y te' => ['y-te-benh-vien'], 'benh vien' => ['y-te-benh-vien'], 'suc khoe' => ['y-te-benh-vien'],
        'giao duc' => ['giao-duc-hoc-phi'],
        'thoi trang' => ['thoi-trang'],
        'sac dep' => ['cham-soc-sac-dep'], 'lam dep' => ['cham-soc-sac-dep'],
        'dien may' => ['dien-may'], 'dien tu' => ['dien-may'],
        'nha sach' => ['nha-sach'],
        'thuong mai dien tu' => ['san-thuong-mai-dien-tu'], 'tmdt' => ['san-thuong-mai-dien-tu'],
        'shopee' => ['shopee'], 'tiki' => ['tiki'], 'lazada' => ['lazada'], 'tiktok' => ['tiktok'],
        'giai tri' => ['ung-dung-so-dich-vu-giai-tri'], 'san pham so' => ['ung-dung-so-dich-vu-giai-tri'],
        'dinh ky' => ['ung-dung-so-dich-vu-giai-tri'], 'subscription' => ['ung-dung-so-dich-vu-giai-tri'],
        // MB JCB Classic/Gold (22/11/2026): "Dịch vụ trả phí hàng kỳ: Google Store, Apple Billing, công cụ AI".
        'tra phi hang ky' => ['ung-dung-so-dich-vu-giai-tri'], 'apple billing' => ['ung-dung-so-dich-vu-giai-tri'],
        // Vé xem phim: "Rạp chiếu phim" nếu chính sách có rule riêng (MSB Online), không thì
        // rơi về danh mục Giải trí như trước (ALIAS_FALLBACK).
        'xem phim' => ['rap-chieu-phim'], 'rap chieu phim' => ['rap-chieu-phim'], 'rap phim' => ['rap-chieu-phim'],
        'xang' => ['xang-dau'],
    ];

    /**
     * Danh mục chung không có rule trong chính sách ⇒ thử các danh mục cụ thể hơn có rule
     * (vd. MSB Online hoàn theo Shopee/Lazada/TikTok, không có "Sàn TMĐT").
     */
    private const ALIAS_FALLBACK = [
        'san-thuong-mai-dien-tu' => ['shopee', 'lazada', 'tiktok', 'tiki', 'mua-sam-truc-tuyen'],
        'rap-chieu-phim' => ['ung-dung-so-dich-vu-giai-tri'],
    ];

    private const NO_SPEND_PATTERN = '/(chi tiêu tối thiểu|doanh số)/iu';

    private const SCOPED_PATTERN = '/(khi hoàn tiền tại|ngoại trừ)/iu';

    /** @var array<string, int>|null */
    private ?array $slugIds = null;

    /** @var array<string, int|null> mcc => default_category_id */
    private array $defaults = [];

    public function __construct(private readonly SpendCategoryTreatment $treatment) {}

    /**
     * Template có hồ sơ MCC (trực tiếp hoặc qua liên kết).
     *
     * @return array<int, int>
     */
    public function templateIdsWithProfiles(): array
    {
        $db = DB::connection('creditcard');

        return $db->table('credit_card_policy_mcc_profiles')->pluck('policy_template_id')
            ->merge($db->table('credit_card_policy_mcc_profile_template_links')->pluck('policy_template_id'))
            ->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
    }

    /**
     * Nguyên văn các dòng LOẠI TRỪ trong hồ sơ MCC của template (kể cả dòng không ghi mã),
     * xếp theo cùng quy tắc với `build()`: nhắc "chi tiêu tối thiểu/doanh số" ⇒ không tính
     * doanh số, còn lại ⇒ không hoàn tiền. Để user đọc tham khảo dưới 2 danh mục đó.
     *
     * @return array<int, array{kind: string, text: string, detail: string|null, codes: array<int, string>}>
     */
    public function exclusionTexts(PolicyTemplate $template): array
    {
        $db = DB::connection('creditcard');
        $profileIds = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->pluck('id')
            ->merge($db->table('credit_card_policy_mcc_profile_template_links')->where('policy_template_id', $template->id)->pluck('policy_mcc_profile_id'))
            ->unique()->values();

        $rows = $db->table('credit_card_policy_mcc_rows')->whereIn('policy_mcc_profile_id', $profileIds)
            ->where('row_type', 'excluded')
            ->orderBy('policy_mcc_profile_id')->orderBy('display_order')->orderBy('id')
            ->get(['id', 'category_name', 'description']);
        $codes = $db->table('credit_card_policy_mcc_row_codes')->whereIn('policy_mcc_row_id', $rows->pluck('id'))
            ->orderBy('id')->get(['policy_mcc_row_id', 'mcc'])->groupBy('policy_mcc_row_id');

        return $rows->map(function ($row) use ($codes): array {
            $text = trim((string) $row->category_name);
            $detail = trim((string) $row->description);

            return [
                'kind' => preg_match(self::NO_SPEND_PATTERN, $text.' '.$detail) ? 'no_spend' : 'no_cashback',
                'text' => $text,
                'detail' => $detail === '' || $detail === $text ? null : $detail,
                'codes' => ($codes[$row->id] ?? collect())->pluck('mcc')->map(fn ($m): string => (string) $m)->unique()->values()->all(),
            ];
        })->filter(fn (array $r): bool => $r['text'] !== '')->values()->all();
    }

    /**
     * Tính (và nếu `$write`) ghi ánh xạ cho một template.
     *
     * @return array{maps: array<int, array<string, mixed>>, report: array<int, array<string, mixed>>}
     */
    public function build(PolicyTemplate $template, bool $write = false): array
    {
        $db = DB::connection('creditcard');
        [$targets, $comboOf] = $this->policyTargets($template);

        $profileIds = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->pluck('id')
            ->merge($db->table('credit_card_policy_mcc_profile_template_links')->where('policy_template_id', $template->id)->pluck('policy_mcc_profile_id'))
            ->unique()->values();

        $rows = $db->table('credit_card_policy_mcc_rows')->whereIn('policy_mcc_profile_id', $profileIds)
            ->orderBy('policy_mcc_profile_id')->orderByRaw("CASE WHEN row_type = 'included' THEN 0 ELSE 1 END")->orderBy('display_order')->orderBy('id')
            ->get(['id', 'row_type', 'category_name', 'description']);
        $codes = $db->table('credit_card_policy_mcc_row_codes')->whereIn('policy_mcc_row_id', $rows->pluck('id'))
            ->orderBy('id')->get(['policy_mcc_row_id', 'mcc'])->groupBy('policy_mcc_row_id');

        $maps = [];
        $report = [];

        foreach ($rows as $row) {
            $rowCodes = ($codes->get($row->id) ?? collect())->pluck('mcc')->map(fn ($m): string => (string) $m)->unique()->values()->all();
            $text = trim($row->category_name.' '.$row->description);
            [$status, $byCode] = $this->resolveRow($row->row_type, (string) $row->category_name, $text, $rowCodes, $targets);

            foreach ($byCode as $mcc => $matchedIds) {
                // Khoá mảng "5411" thành int ⇒ ép lại chuỗi, để hasPrimary() so được (22/11/2026).
                $mcc = (string) $mcc;
                // Danh mục khớp (cái đầu là chính) + các danh mục cùng combo với chúng.
                $ids = $matchedIds;
                foreach ($matchedIds as $matched) {
                    $ids = array_merge($ids, $comboOf[$matched] ?? []);
                }
                $ids = array_values(array_unique($ids));

                foreach ($ids as $i => $categoryId) {
                    $key = $mcc.'|'.$categoryId;
                    if (isset($maps[$key])) {
                        continue;
                    }
                    $maps[$key] = [
                        'policy_template_id' => (int) $template->id,
                        'mcc' => $mcc,
                        'category_id' => $categoryId,
                        // Dòng chính: danh mục khớp trực tiếp, và MCC chưa có dòng chính từ dòng hồ sơ trước.
                        'is_primary' => $i === 0 && ! $this->hasPrimary($maps, $mcc),
                        'source' => PolicyMccCategoryMap::SOURCE_PROFILE,
                        'policy_mcc_row_id' => (int) $row->id,
                    ];
                }
            }

            $report[] = [
                'template_id' => (int) $template->id,
                'template' => (string) $template->name,
                'row_type' => $row->row_type,
                'row' => (string) $row->category_name,
                'codes' => count($rowCodes),
                'mapped_codes' => count($byCode),
                'status' => $status,
                'categories' => implode(', ', array_unique(array_map(fn ($id) => $this->nameOf($id), array_merge(...array_values($byCode ?: [[]]))))),
            ];
        }

        if ($write) {
            DB::connection('creditcard')->transaction(function () use ($template, $maps): void {
                PolicyMccCategoryMap::query()->where('policy_template_id', $template->id)
                    ->where('source', PolicyMccCategoryMap::SOURCE_PROFILE)->delete();
                $adminRows = PolicyMccCategoryMap::query()->where('policy_template_id', $template->id)
                    ->get(['mcc', 'category_id', 'is_primary']);
                $admin = $adminRows->map(fn ($m) => $m->mcc.'|'.$m->category_id)->flip();
                // MCC admin đã chọn danh mục CHÍNH riêng cho thẻ này ⇒ admin thắng: bỏ mọi ánh xạ
                // sinh từ hồ sơ của mã đó, tránh hai dòng chính (22/11/2026).
                $adminPrimary = $adminRows->where('is_primary', true)->pluck('mcc')->map(fn ($m): string => (string) $m)->flip();

                foreach ($maps as $key => $map) {
                    if (! isset($admin[$key]) && ! isset($adminPrimary[$map['mcc']])) {
                        PolicyMccCategoryMap::create($map);
                    }
                }
            });
        }

        return ['maps' => array_values($maps), 'report' => $report];
    }

    /**
     * @param  array<int, string>  $codes
     * @param  array<int, true>  $targets
     * @return array{0: string, 1: array<string, array<int, int>>} [trạng thái, mcc => danh mục (cái đầu là chính)]
     */
    private function resolveRow(string $type, string $name, string $text, array $codes, array $targets): array
    {
        if ($codes === []) {
            return ['no_codes', []];
        }

        if ($type === 'excluded') {
            if (preg_match(self::SCOPED_PATTERN, $text) === 1) {
                return ['skipped_scoped', []];
            }
            $slug = preg_match(self::NO_SPEND_PATTERN, $text) === 1 ? SpendCategoryTreatment::SLUG_NO_SPEND : SpendCategoryTreatment::SLUG_NO_CASHBACK;
            $id = $this->treatment->idFor($slug);

            return $id === null ? ['missing_category', []] : [$slug, array_fill_keys($codes, [$id])];
        }

        if (preg_match(MccEligibilityService::BASE_ROW_PATTERN, $name) === 1) {
            return ['skipped_base', []];
        }

        $hits = $this->aliasIds($name, $targets);

        $byCode = [];
        foreach ($codes as $mcc) {
            if ($hits !== []) {
                $byCode[$mcc] = $hits;

                continue;
            }
            $default = $this->defaultCategory($mcc);
            if ($default !== null && isset($targets[$default])) {
                $byCode[$mcc] = [$default];
            }
        }

        if ($byCode === []) {
            return ['unmatched', []];
        }

        return [$hits !== [] ? 'matched_name' : (count($byCode) === count($codes) ? 'matched_mcc_default' : 'partial_mcc_default'), $byCode];
    }

    /**
     * Danh mục có rule trong blueprint mặc định của template, và danh mục cùng combo.
     *
     * @return array{0: array<int, true>, 1: array<int, array<int, int>>}
     */
    private function policyTargets(PolicyTemplate $template): array
    {
        $blueprint = $template->defaultBlueprint();
        if ($blueprint === null) {
            return [[], []];
        }

        $db = DB::connection('creditcard');
        $tierIds = $db->table('credit_card_policy_tiers')->where('policy_id', $blueprint->id)->pluck('id');
        $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tierIds)
            ->where('scope_type', PolicyTierCategory::SCOPE_CATEGORY)->get(['category_id', 'combo_id']);

        $targets = [];
        $comboOf = [];

        foreach ($rules as $rule) {
            if ($rule->category_id !== null) {
                $targets[(int) $rule->category_id] = true;
            }
        }

        $comboIds = $rules->pluck('combo_id')->filter()->unique();
        $items = $db->table('credit_card_category_combo_items')->whereIn('combo_id', $comboIds)->get(['combo_id', 'category_id'])->groupBy('combo_id');

        $direct = $targets;

        foreach ($items as $members) {
            // Danh mục có rule riêng thì không gộp theo combo (mức hoàn có thể khác).
            $ids = array_values(array_filter(
                $members->pluck('category_id')->map(fn ($id): int => (int) $id)->all(),
                fn (int $id): bool => ! isset($direct[$id]),
            ));

            foreach ($ids as $id) {
                $targets[$id] = true;
                $comboOf[$id] = array_values(array_unique(array_merge($comboOf[$id] ?? [], array_diff($ids, [$id]))));
            }
        }

        return [$targets, $comboOf];
    }

    /**
     * Danh mục khớp tên dòng hồ sơ, theo thứ tự xuất hiện. Cụm DÀI khớp trước và được
     * xoá khỏi chuỗi, để "thương mại điện tử" không khớp thêm "điện tử" (Điện máy).
     * Danh mục khớp mà chính sách không có rule ⇒ thử ALIAS_FALLBACK.
     *
     * @param  array<int, true>  $targets
     * @return array<int, int>
     */
    private function aliasIds(string $name, array $targets): array
    {
        $text = ' '.trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($name)))).' ';
        $aliases = self::ALIASES;
        uksort($aliases, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $found = []; // vị trí => slug
        foreach ($aliases as $alias => $slugs) {
            while (($pos = strpos($text, ' '.$alias.' ')) !== false) {
                foreach ($slugs as $slug) {
                    $found[$pos][] = $slug;
                }
                $text = substr_replace($text, ' '.str_repeat('#', strlen($alias)).' ', $pos, strlen($alias) + 2);
            }
        }
        ksort($found);

        $ids = [];
        foreach (array_merge(...array_values($found ?: [[]])) as $slug) {
            $id = $this->slugIds()[$slug] ?? null;
            if ($id !== null && isset($targets[$id])) {
                $ids[] = $id;

                continue;
            }
            foreach (self::ALIAS_FALLBACK[$slug] ?? [] as $fallback) {
                $fid = $this->slugIds()[$fallback] ?? null;
                if ($fid !== null && isset($targets[$fid])) {
                    $ids[] = $fid;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function defaultCategory(string $mcc): ?int
    {
        if (! array_key_exists($mcc, $this->defaults)) {
            $id = DB::connection('creditcard')->table('credit_card_mcc_codes')->where('mcc', $mcc)->value('default_category_id');
            $this->defaults[$mcc] = $id === null ? null : (int) $id;
        }

        return $this->defaults[$mcc];
    }

    /** @param array<string, array<string, mixed>> $maps */
    private function hasPrimary(array $maps, string $mcc): bool
    {
        foreach ($maps as $map) {
            if ($map['mcc'] === $mcc && $map['is_primary']) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> */
    private function slugIds(): array
    {
        return $this->slugIds ??= Category::query()->where('scope', Category::SCOPE_SYSTEM)
            ->pluck('id', 'slug')->map(fn ($id): int => (int) $id)->all();
    }

    private function nameOf(int $id): string
    {
        static $names = [];

        return $names[$id] ??= (string) Category::query()->whereKey($id)->value('name');
    }
}
