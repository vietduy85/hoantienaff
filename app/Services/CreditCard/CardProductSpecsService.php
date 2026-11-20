<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
use Carbon\CarbonImmutable;

/**
 * Thông số SẢN PHẨM của từng mẫu thẻ hệ thống (phí thường niên, chu kỳ thu, mức miễn
 * phí, phí thẻ phụ, phí ngoại tệ, phòng chờ, khuyến mãi mở thẻ, mở online, mở sang ngang,
 * tình trạng phát hành, nguồn + ngày tra). Ghi chú = ghi chú riêng của hạng + ghi chú chung.
 *
 * Nguồn, TỪNG TRƯỜNG riêng: ô riêng của mẫu trong hồ sơ MCC
 * (`credit_card_policy_mcc_profile_template_fees`) → ô chung của hồ sơ → (chỉ phí
 * thường niên) bài RCGV. Hồ sơ SỞ HỮU mẫu được xét trước hồ sơ dùng chung.
 * NULL = chưa có dữ liệu — KHÔNG được coi là 0/không có. CHỈ ĐỌC.
 */
class CardProductSpecsService
{
    public const SOURCE_OFFICIAL = 'official';

    public const SOURCE_RCGV = 'rcgv';

    /** Trường lấy theo cặp (ô riêng của mẫu, ô chung của hồ sơ). */
    private const FIELDS = [
        'waiver_spend' => ['annual_spend_for_annual_fee_waiver', 'annual_spend_for_annual_fee_waiver'],
        'foreign_fee_percent' => ['foreign_fee_percent', 'foreign_fee_percent'],
        'lounge_visits_per_year' => ['lounge_visits_per_year', 'lounge_visits_per_year'],
        'welcome_offer' => ['welcome_offer', 'welcome_offer'],
        'welcome_offer_until' => ['welcome_offer_until', 'welcome_offer_until'],
        'online_application' => ['online_application', 'online_application'],
        'card_to_card_issuance' => ['card_to_card_issuance', 'card_to_card_issuance'],
        'availability_note' => ['availability_note', 'availability_note'],
        'info_source_url' => ['info_source_url', 'info_source_url'],
        'info_checked_at' => ['info_checked_at', 'info_checked_at'],
    ];

    public function __construct(private AnnualFeeSuggestionService $suggestions) {}

    /**
     * @param  list<int>  $templateIds
     * @return array<int, array<string, mixed>> templateId => thông số
     */
    public function forTemplates(array $templateIds): array
    {
        $templateIds = array_values(array_unique(array_map('intval', array_filter($templateIds))));

        if ($templateIds === []) {
            return [];
        }

        $profiles = PolicyMccProfile::query()
            ->with(['templateLinks:id,policy_mcc_profile_id,policy_template_id', 'templateFees'])
            ->where(fn ($q) => $q->whereIn('policy_template_id', $templateIds)
                ->orWhereHas('templateLinks', fn ($l) => $l->whereIn('policy_template_id', $templateIds)))
            ->orderBy('id')
            ->get();

        $names = PolicyTemplate::query()->whereKey($templateIds)->pluck('name', 'id');
        $today = CarbonImmutable::today();
        $out = [];

        foreach ($templateIds as $templateId) {
            // Hồ sơ sở hữu mẫu trước, hồ sơ dùng chung sau.
            $applicable = $profiles
                ->filter(fn (PolicyMccProfile $p): bool => in_array($templateId, $p->allTemplateIds(), true))
                ->sortBy(fn (PolicyMccProfile $p): int => (int) $p->policy_template_id === $templateId ? 0 : 1)
                ->values();

            $specs = [
                'annual_fee' => null,
                'annual_fee_cycle_months' => 12,
                'annual_fee_source' => null,
            ];

            foreach (array_keys(self::FIELDS) as $field) {
                $specs[$field] = null;
            }

            $specs['supplementary_fee'] = null;
            $notes = [];

            foreach ($applicable as $profile) {
                $own = $profile->templateFees->firstWhere('policy_template_id', $templateId);

                // Ghi chú: riêng của hạng TRƯỚC, rồi ghi chú chung — ghép, không thay thế.
                foreach ([$own?->annual_fee_note, $profile->annual_fee_note] as $text) {
                    $text = trim((string) $text);
                    if ($text !== '' && ! in_array($text, $notes, true)) {
                        $notes[] = $text;
                    }
                }

                // Phí thẻ phụ chỉ có ô chung của hồ sơ.
                if ($specs['supplementary_fee'] === null && $profile->annual_fee_supplementary !== null) {
                    $specs['supplementary_fee'] = (string) $profile->annual_fee_supplementary;
                }

                if ($specs['annual_fee'] === null) {
                    if ($own?->annual_fee !== null) {
                        $specs['annual_fee'] = (string) $own->annual_fee;
                        $specs['annual_fee_cycle_months'] = (int) ($own->annual_fee_cycle_months ?? $profile->annual_fee_cycle_months ?? 12);
                        $specs['annual_fee_source'] = self::SOURCE_OFFICIAL;
                    } elseif ($profile->annual_fee_primary !== null) {
                        $specs['annual_fee'] = (string) $profile->annual_fee_primary;
                        $specs['annual_fee_cycle_months'] = (int) ($profile->annual_fee_cycle_months ?? 12);
                        $specs['annual_fee_source'] = self::SOURCE_OFFICIAL;
                    }
                }

                foreach (self::FIELDS as $field => [$ownColumn, $commonColumn]) {
                    if ($specs[$field] === null) {
                        $specs[$field] = $own?->{$ownColumn} ?? $profile->{$commonColumn};
                    }
                }
            }

            $specs['note'] = $notes === [] ? null : implode(' ', $notes);
            $specs['profile_ids'] = $applicable->pluck('id')->map(fn ($id): int => (int) $id)->all();

            if ($specs['annual_fee'] === null) {
                $rcgv = $this->suggestions->rcgvValues((string) ($names[$templateId] ?? ''));

                if ($rcgv['annual_fee'] !== null) {
                    $specs['annual_fee'] = (string) $rcgv['annual_fee'];
                    $specs['annual_fee_source'] = self::SOURCE_RCGV;
                }
            }

            $out[$templateId] = $this->normalize($specs, $today);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $specs
     * @return array<string, mixed>
     */
    private function normalize(array $specs, CarbonImmutable $today): array
    {
        $cycle = in_array((int) $specs['annual_fee_cycle_months'], [1, 3, 6, 12], true) ? (int) $specs['annual_fee_cycle_months'] : 12;
        $annual = $specs['annual_fee'] === null ? null : (float) $specs['annual_fee'];
        $until = $specs['welcome_offer_until'];
        $until = $until === null ? null : CarbonImmutable::parse((string) $until)->startOfDay();
        $offer = trim((string) ($specs['welcome_offer'] ?? ''));

        return [
            'annual_fee' => $annual,
            // Số tiền mỗi lần thu = phí năm × chu kỳ / 12 (chỉ để hiển thị).
            'annual_fee_per_cycle' => $annual === null ? null : round($annual * $cycle / 12),
            'annual_fee_cycle_months' => $cycle,
            'annual_fee_source' => $specs['annual_fee_source'],
            'waiver_spend' => $specs['waiver_spend'] === null ? null : (float) $specs['waiver_spend'],
            'foreign_fee_percent' => $specs['foreign_fee_percent'] === null ? null : (float) $specs['foreign_fee_percent'],
            'lounge_visits_per_year' => $specs['lounge_visits_per_year'] === null ? null : (int) $specs['lounge_visits_per_year'],
            'note' => $specs['note'] === null ? null : (string) $specs['note'],
            'welcome_offer' => $offer === '' ? null : $offer,
            'welcome_offer_until' => $until?->toDateString(),
            // Khuyến mãi còn hiệu lực: có nội dung và (không ghi hạn hoặc chưa hết hạn).
            'welcome_offer_active' => $offer !== '' && ($until === null || $until->greaterThanOrEqualTo($today)),
            'online_application' => $specs['online_application'] === null ? null : (bool) $specs['online_application'],
            'card_to_card_issuance' => $specs['card_to_card_issuance'] === null ? null : (bool) $specs['card_to_card_issuance'],
            'supplementary_fee' => $specs['supplementary_fee'] === null ? null : (float) $specs['supplementary_fee'],
            // Tình trạng phát hành: có nội dung ⇒ thẻ không còn mở mới / không còn trên trang chủ NH.
            'availability_note' => $this->text($specs['availability_note']),
            'info_source_url' => $this->text($specs['info_source_url']),
            'info_checked_at' => $specs['info_checked_at'] === null ? null : CarbonImmutable::parse((string) $specs['info_checked_at'])->toDateString(),
            'profile_ids' => $specs['profile_ids'],
        ];
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
