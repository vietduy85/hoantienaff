<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileTemplateFee;
use App\Models\CreditCard\PolicyTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sửa THÔNG SỐ THẺ (phí, phí ngoại tệ, phòng chờ, khuyến mãi, mở online/sang ngang, tình
 * trạng phát hành, nguồn) từ trang "Lưu ý hồ sơ". Chỉ là thông tin tham khảo — không đụng
 * cashback, blueprint, ví hay giao dịch.
 *
 * Nơi ghi, theo hồ sơ MCC áp dụng cho mẫu (hồ sơ SỞ HỮU mẫu trước, rồi hồ sơ dùng chung):
 *   - `profile`: hồ sơ chỉ áp dụng cho MỘT mẫu ⇒ ghi ô chung của hồ sơ.
 *   - `tier`: hồ sơ dùng chung nhiều hạng ⇒ ghi ô RIÊNG của hạng
 *     (`credit_card_policy_mcc_profile_template_fees`); ô trống = dùng giá trị chung.
 *   - `none`: mẫu chưa có hồ sơ MCC ⇒ không sửa được ở đây.
 * Ô trống luôn lưu NULL (= chưa rõ), không tự đổi thành 0.
 */
class CardProductSpecsEditor
{
    public const MODE_PROFILE = 'profile';

    public const MODE_TIER = 'tier';

    public const MODE_NONE = 'none';

    /** Trường form => [cột hồ sơ, cột ô riêng của hạng (null = không có)]. */
    public const FIELDS = [
        'annual_fee' => ['annual_fee_primary', 'annual_fee'],
        'annual_fee_cycle_months' => ['annual_fee_cycle_months', 'annual_fee_cycle_months'],
        'annual_fee_supplementary' => ['annual_fee_supplementary', null],
        'annual_spend_for_annual_fee_waiver' => ['annual_spend_for_annual_fee_waiver', 'annual_spend_for_annual_fee_waiver'],
        'foreign_fee_percent' => ['foreign_fee_percent', 'foreign_fee_percent'],
        'lounge_visits_per_year' => ['lounge_visits_per_year', 'lounge_visits_per_year'],
        'annual_fee_note' => ['annual_fee_note', 'annual_fee_note'],
        'welcome_offer' => ['welcome_offer', 'welcome_offer'],
        'welcome_offer_until' => ['welcome_offer_until', 'welcome_offer_until'],
        'online_application' => ['online_application', 'online_application'],
        'card_to_card_issuance' => ['card_to_card_issuance', 'card_to_card_issuance'],
        'availability_note' => ['availability_note', 'availability_note'],
        'info_source_url' => ['info_source_url', 'info_source_url'],
        'info_checked_at' => ['info_checked_at', 'info_checked_at'],
    ];

    private const MONEY = ['annual_fee', 'annual_fee_supplementary', 'annual_spend_for_annual_fee_waiver'];

    private const DATES = ['welcome_offer_until', 'info_checked_at'];

    private const BOOLS = ['online_application', 'card_to_card_issuance'];

    /**
     * Rule validate cho form sửa thông số.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'annual_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'annual_fee_cycle_months' => ['nullable', 'in:1,3,6,12'],
            'annual_fee_supplementary' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'annual_spend_for_annual_fee_waiver' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'foreign_fee_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lounge_visits_per_year' => ['nullable', 'integer', 'min:0', 'max:999'],
            'annual_fee_note' => ['nullable', 'string', 'max:500'],
            'welcome_offer' => ['nullable', 'string', 'max:500'],
            'welcome_offer_until' => ['nullable', 'date'],
            'online_application' => ['nullable', 'in:0,1'],
            'card_to_card_issuance' => ['nullable', 'in:0,1'],
            'availability_note' => ['nullable', 'string', 'max:500'],
            'info_source_url' => ['nullable', 'url:http,https', 'max:500'],
            'info_checked_at' => ['nullable', 'date', 'before_or_equal:today'],
        ];
    }

    /**
     * Nơi ghi + giá trị hiện tại (dạng chuỗi cho form) cho nhiều mẫu, một lần truy vấn.
     *
     * @param  Collection<int, PolicyTemplate>  $templates
     * @return array<int, array{mode:string, profile:PolicyMccProfile|null, values:array<string,string>, common:array<string,string>}>
     */
    public function targets(Collection $templates): array
    {
        $ids = $templates->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $profiles = PolicyMccProfile::query()
            ->with(['templateLinks:id,policy_mcc_profile_id,policy_template_id', 'templateFees'])
            ->where(fn ($q) => $q->whereIn('policy_template_id', $ids)
                ->orWhereHas('templateLinks', fn ($l) => $l->whereIn('policy_template_id', $ids)))
            ->orderBy('id')
            ->get();

        $out = [];

        foreach ($ids as $templateId) {
            $out[$templateId] = $this->targetFrom($profiles, $templateId);
        }

        return $out;
    }

    /**
     * @return array{mode:string, profile:PolicyMccProfile|null, values:array<string,string>, common:array<string,string>}
     */
    public function target(PolicyTemplate $template): array
    {
        return $this->targets(collect([$template]))[(int) $template->id];
    }

    /**
     * Lưu thông số đã validate. Trả về chế độ đã ghi.
     *
     * @param  array<string, mixed>  $validated
     */
    public function save(PolicyTemplate $template, array $validated): string
    {
        $target = $this->target($template);
        $profile = $target['profile'];

        if ($target['mode'] === self::MODE_NONE || $profile === null) {
            return self::MODE_NONE;
        }

        DB::connection('creditcard')->transaction(function () use ($target, $profile, $template, $validated): void {
            if ($target['mode'] === self::MODE_PROFILE) {
                $changes = [];

                foreach (self::FIELDS as $field => [$column]) {
                    $changes[$column] = $this->clean($field, $validated[$field] ?? null);
                }

                // Cột chu kỳ của hồ sơ NOT NULL (mặc định 12 tháng).
                $changes['annual_fee_cycle_months'] ??= 12;
                $profile->forceFill($changes)->save();

                return;
            }

            $changes = [];

            foreach (self::FIELDS as $field => [, $column]) {
                if ($column !== null) {
                    $changes[$column] = $this->clean($field, $validated[$field] ?? null);
                }
            }

            PolicyMccProfileTemplateFee::query()->updateOrCreate(
                ['policy_mcc_profile_id' => $profile->id, 'policy_template_id' => (int) $template->id],
                $changes,
            );
        });

        return $target['mode'];
    }

    /**
     * @param  Collection<int, PolicyMccProfile>  $profiles
     * @return array{mode:string, profile:PolicyMccProfile|null, values:array<string,string>, common:array<string,string>}
     */
    private function targetFrom(Collection $profiles, int $templateId): array
    {
        $profile = $profiles
            ->filter(fn (PolicyMccProfile $p): bool => in_array($templateId, $p->allTemplateIds(), true))
            ->sortBy(fn (PolicyMccProfile $p): int => (int) $p->policy_template_id === $templateId ? 0 : 1)
            ->first();

        if ($profile === null) {
            return ['mode' => self::MODE_NONE, 'profile' => null, 'values' => [], 'common' => []];
        }

        $common = [];

        foreach (self::FIELDS as $field => [$column]) {
            $common[$field] = $this->formValue($field, $profile->getAttribute($column));
        }

        if (count($profile->allTemplateIds()) <= 1) {
            return ['mode' => self::MODE_PROFILE, 'profile' => $profile, 'values' => $common, 'common' => []];
        }

        $own = $profile->templateFees->firstWhere('policy_template_id', $templateId);
        $values = [];

        foreach (self::FIELDS as $field => [, $column]) {
            $values[$field] = $column === null || $own === null ? '' : $this->formValue($field, $own->getAttribute($column));
        }

        return ['mode' => self::MODE_TIER, 'profile' => $profile, 'values' => $values, 'common' => $common];
    }

    /** Giá trị DB → chuỗi cho ô form ('' = trống). */
    private function formValue(string $field, mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (in_array($field, self::DATES, true)) {
            return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
        }

        if (in_array($field, self::BOOLS, true)) {
            return $value ? '1' : '0';
        }

        if (in_array($field, self::MONEY, true) || $field === 'foreign_fee_percent') {
            // "999000.00" → "999000"; "3.50" → "3.5" (chuỗi, không qua float).
            $text = (string) $value;

            return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
        }

        return (string) $value;
    }

    /** Chuỗi form → giá trị lưu DB (trống ⇒ NULL). */
    private function clean(string $field, mixed $value): mixed
    {
        $value = is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : $value;

        if ($value === null || $value === '') {
            return null;
        }

        return match (true) {
            in_array($field, self::BOOLS, true) => $value === '1' || $value === 1 || $value === true,
            in_array($field, ['annual_fee_cycle_months', 'lounge_visits_per_year'], true) => (int) $value,
            default => (string) $value,
        };
    }
}
