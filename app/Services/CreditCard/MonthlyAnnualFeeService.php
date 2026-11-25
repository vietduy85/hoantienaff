<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\UserCard;
use App\Support\CreditCard\Decimal;

/**
 * Quy PHÍ THƯỜNG NIÊN (VNĐ/năm) về PHÍ MỖI THÁNG cho "Gợi ý thẻ" và "Tối ưu bộ thẻ"
 * khi bật tuỳ chọn "Tính phí thường niên" (mọi user, từ 21/11/2026).
 *
 * Quy ước (chốt 19/11/2026):
 *   - Mọi phí lưu trong hệ thống là phí NĂM. Thẻ thu phí theo tháng/quý được nhập
 *     thành phí năm (×12 / ×4) kèm ghi chú — service KHÔNG tự đoán kỳ thu phí.
 *   - Phí tháng = phí năm / 12, làm tròn tới đồng (nửa lên).
 *   - Miễn phí khi chi tiêu tháng của thẻ × 12 ≥ mức chi tiêu miễn phí năm.
 *   - Chưa có số phí (NULL) ⇒ `known = false`, phí tháng 0 — KHÔNG coi là thẻ miễn phí.
 *
 * Nguồn, theo thứ tự: số user nhập trên thẻ (thẻ của tôi) → hồ sơ MCC chính thức
 * của mẫu (ô riêng hạng → ô chung) → bài RCGV (qua {@see CardProductSpecsService}). CHỈ ĐỌC, chỉ để
 * hiển thị/xếp hạng mô phỏng — không ghi DB, không đụng tính hoàn tiền hay ví.
 */
class MonthlyAnnualFeeService
{
    public const SOURCE_CARD = 'card';

    public function __construct(
        private AnnualFeeSuggestionService $suggestions,
        private CardProductSpecsService $specs,
    ) {}

    /**
     * Phí NĂM của mẫu chính sách hệ thống — cùng nguồn với trang tra cứu
     * ({@see CardProductSpecsService}: ô riêng của hạng → ô chung hồ sơ → RCGV), nên hồ sơ
     * DÙNG CHUNG nhiều hạng (VIB One, VIB Max) lấy đúng phí của từng hạng và phí 0đ được
     * hiểu là miễn phí (khác NULL = chưa rõ). Mức chi tiêu miễn phí: hồ sơ, thiếu thì RCGV.
     *
     * @param  list<int>  $templateIds
     * @return array<int, array{annual_fee: string|null, waiver_spend: string|null, source: string|null}>
     */
    public function forTemplates(array $templateIds): array
    {
        $templateIds = array_values(array_unique(array_map('intval', array_filter($templateIds))));

        if ($templateIds === []) {
            return [];
        }

        // Chỉ mẫu HỆ THỐNG có phí theo mẫu (như trước); mẫu khác ⇒ chưa rõ.
        $system = PolicyTemplate::query()->whereKey($templateIds)->system()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $specs = $this->specs->forTemplates($system);
        $missingWaiver = array_values(array_filter($system, fn (int $id): bool => ($specs[$id]['waiver_spend'] ?? null) === null));
        $suggested = $missingWaiver === []
            ? []
            : $this->suggestions->forTemplates(PolicyTemplate::query()->whereKey($missingWaiver)->get());

        $out = [];

        foreach ($templateIds as $templateId) {
            $s = $specs[$templateId] ?? [];
            $fee = $s['annual_fee'] ?? null;
            $waiver = $s['waiver_spend'] ?? ($suggested[$templateId]['annual_fee_waiver_spend'] ?? null);

            $out[$templateId] = [
                'annual_fee' => $fee === null ? null : Decimal::money(number_format((float) $fee, 2, '.', '')),
                'waiver_spend' => $waiver === null ? null : Decimal::money(number_format((float) $waiver, 2, '.', '')),
                'source' => $fee === null ? null : ($s['annual_fee_source'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * Phí NĂM của thẻ user: số trên thẻ, thiếu thì lấy theo mẫu (từng trường riêng).
     *
     * @param  array<int, int|null>  $templateByCard  cardId => templateId (null nếu không rõ)
     * @return array<int, array{annual_fee: string|null, waiver_spend: string|null, source: string|null}>
     */
    public function forCards(array $templateByCard): array
    {
        if ($templateByCard === []) {
            return [];
        }

        $cards = UserCard::query()
            ->whereKey(array_keys($templateByCard))
            ->get(['id', 'annual_fee', 'annual_fee_waiver_spend'])
            ->keyBy('id');

        $byTemplate = $this->forTemplates(array_values(array_filter($templateByCard)));

        $out = [];

        foreach ($templateByCard as $cardId => $templateId) {
            $card = $cards->get($cardId);
            $fallback = $templateId !== null ? ($byTemplate[$templateId] ?? null) : null;

            $fee = $card?->annual_fee;
            $source = $fee !== null ? self::SOURCE_CARD : ($fallback['source'] ?? null);

            $out[(int) $cardId] = [
                'annual_fee' => $fee ?? ($fallback['annual_fee'] ?? null),
                'waiver_spend' => $card?->annual_fee_waiver_spend ?? ($fallback['waiver_spend'] ?? null),
                'source' => $source,
            ];
        }

        return $out;
    }

    /**
     * Phí MỖI THÁNG cho một mức chi tiêu tháng trên thẻ.
     *
     * @param  array{annual_fee: string|null, waiver_spend: string|null, source: string|null}|null  $info
     * @return array{known: bool, source: string|null, annual_fee: string|null, monthly_fee_full: string|null, waiver_spend: string|null, waived: bool, monthly_fee: string}
     */
    public static function monthly(?array $info, string $monthlySpend): array
    {
        $annual = $info['annual_fee'] ?? null;
        $waiver = $info['waiver_spend'] ?? null;

        if ($annual === null || $annual === '') {
            return [
                'known' => false,
                'source' => null,
                'annual_fee' => null,
                'monthly_fee_full' => null,
                'waiver_spend' => $waiver === null ? null : Decimal::money($waiver),
                'waived' => false,
                'monthly_fee' => '0.00',
            ];
        }

        $annual = Decimal::money($annual);
        $monthlyFull = self::monthlyOf($annual);

        $waived = $waiver !== null
            && Decimal::isPositive(Decimal::money($waiver))
            && bccomp(bcmul(Decimal::money($monthlySpend), '12', 2), Decimal::money($waiver), 2) >= 0;

        return [
            'known' => true,
            'source' => $info['source'] ?? null,
            'annual_fee' => $annual,
            'monthly_fee_full' => $monthlyFull,
            'waiver_spend' => $waiver === null ? null : Decimal::money($waiver),
            'waived' => $waived,
            'monthly_fee' => $waived ? '0.00' : $monthlyFull,
        ];
    }

    /** Phí năm / 12, làm tròn tới đồng (nửa lên). Phí năm âm không hợp lệ ⇒ 0. */
    public static function monthlyOf(string $annual): string
    {
        $annual = Decimal::money($annual);

        if (! Decimal::isPositive($annual)) {
            return '0.00';
        }

        return Decimal::money(bcdiv(bcadd($annual, '6', 2), '12', 0));
    }
}
