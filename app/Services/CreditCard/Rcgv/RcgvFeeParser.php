<?php

namespace App\Services\CreditCard\Rcgv;

/**
 * Đọc số tiền phí thường niên / mức chi tiêu miễn phí từ chữ tự do của RCGV.
 *
 * Quy tắc (theo yêu cầu 18/11/2026 + quy tắc dữ liệu phí của dự án):
 *  - "Miễn phí năm đầu" KHÔNG tính: lấy phí từ năm 2 nếu có số.
 *  - Chỉ ghi "miễn phí"/không có số ⇒ NULL (không ghi 0).
 *  - Nhiều mức (nhiều hạng/hạn mức), "khoảng", "theo biểu phí từng thời kỳ", "chưa VAT" ⇒ NULL.
 *  - Trong cùng một bài các chỗ ghi phí mâu thuẫn nhau ⇒ NULL.
 */
class RcgvFeeParser
{
    private const UNCLEAR = ['khoảng', 'đối chiếu', 'từng thời kỳ', 'chưa vat', 'tùy', 'tuỳ', 'cần kiểm tra', 'theo chương trình'];

    /** @return list<int> các số tiền (VND) xuất hiện trong chuỗi */
    public static function amounts(string $text): array
    {
        $text = mb_strtolower($text);
        // Bỏ phần trăm (lãi suất/phí %) để không lẫn với số tiền.
        $text = (string) preg_replace('/\d+(?:[.,]\d+)?\s*%/u', ' ', $text);

        preg_match_all(
            '/(\d{1,3}(?:\.\d{3})+|\d+(?:,\d+)?)\s*(tỷ|triệu|tr\b|k\b|nghìn|ngàn)?/u',
            $text, $m, PREG_SET_ORDER
        );

        $out = [];
        foreach ($m as $hit) {
            $raw = $hit[1];
            $unit = $hit[2] ?? '';
            $number = str_contains($raw, '.') ? (float) str_replace('.', '', $raw) : (float) str_replace(',', '.', $raw);
            $value = match (true) {
                $unit === 'tỷ' => $number * 1_000_000_000,
                in_array($unit, ['triệu', 'tr'], true) => $number * 1_000_000,
                in_array($unit, ['k', 'nghìn', 'ngàn'], true) => $number * 1_000,
                default => $number,
            };
            // Số trần không đơn vị và quá nhỏ (vd "năm 2", "55 ngày") không phải tiền.
            if ($unit === '' && $value < 10_000) {
                continue;
            }
            $out[] = (int) round($value);
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array{kind: 'amount'|'free'|'unknown', value: int|null}
     */
    public static function yearlyFee(?string $text): array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return ['kind' => 'unknown', 'value' => null];
        }
        $lower = mb_strtolower($text);

        foreach (self::UNCLEAR as $word) {
            if (str_contains($lower, $word)) {
                return ['kind' => 'unknown', 'value' => null];
            }
        }

        // Chỉ xét phần sau "từ năm thứ 2" / "năm sau" / "sau đó" nếu có.
        if (preg_match('/(từ năm thứ (?:2|hai)|năm thứ (?:2|hai)|từ năm 2|năm sau|, sau|sau đó)(.*)$/us', $lower, $m)) {
            $lower = $m[2];
        }

        $amounts = array_values(array_filter(self::amounts($lower), fn ($v) => $v >= 10_000 && $v <= 100_000_000));

        if (count($amounts) === 1) {
            return ['kind' => 'amount', 'value' => $amounts[0]];
        }
        if ($amounts === [] && (str_contains($lower, 'miễn phí') || str_contains($lower, 'không phí') || str_contains($lower, 'không thu'))) {
            return ['kind' => 'free', 'value' => null];
        }

        return ['kind' => 'unknown', 'value' => null];
    }

    /** Mức chi tiêu/doanh số để được miễn phí thường niên năm sau; NULL nếu không rõ hoặc nhiều mức. */
    public static function waiverSpend(?string $text): ?int
    {
        $lower = mb_strtolower(trim((string) $text));
        if ($lower === '' || (! str_contains($lower, 'chi tiêu') && ! str_contains($lower, 'doanh số'))) {
            return null;
        }
        foreach (self::UNCLEAR as $word) {
            if (str_contains($lower, $word)) {
                return null;
            }
        }

        $amounts = array_values(array_filter(self::amounts($lower), fn ($v) => $v >= 1_000_000));

        return count($amounts) === 1 ? $amounts[0] : null;
    }

    /**
     * Gợi ý từ MỘT bài thẻ RCGV đã bóc tách.
     *
     * @param  array<string, mixed>  $parsed
     * @return array{annual_fee: int|null, annual_fee_waiver_spend: int|null, fee_conflict: bool}
     */
    public static function fromParsedCard(array $parsed): array
    {
        $facts = (array) ($parsed['facts'] ?? []);
        $specs = (array) ($parsed['specs'] ?? []);

        $candidates = array_filter([
            $specs['Phí thường niên'] ?? null,
            $facts['Phí thường niên thẻ chính'] ?? $facts['Phí thường niên'] ?? $facts['Phí thường niên tham khảo'] ?? null,
            $parsed['fee_sentence'] ?? null,
        ], fn ($v) => is_string($v) && trim($v) !== '');

        $values = [];
        $saysFree = false;
        foreach ($candidates as $text) {
            $r = self::yearlyFee($text);
            if ($r['kind'] === 'amount') {
                $values[] = $r['value'];
            } elseif ($r['kind'] === 'free') {
                $saysFree = true;
            }
        }
        $values = array_values(array_unique($values));
        $conflict = count($values) > 1 || ($values !== [] && $saysFree);

        $waivers = array_values(array_unique(array_filter([
            self::waiverSpend($facts['Miễn phí thường niên năm sau'] ?? null),
            self::waiverSpend($facts['Ưu đãi phí thường niên'] ?? null),
        ])));

        return [
            'annual_fee' => ! $conflict && count($values) === 1 ? $values[0] : null,
            'annual_fee_waiver_spend' => count($waivers) === 1 ? $waivers[0] : null,
            'fee_conflict' => $conflict,
        ];
    }
}
