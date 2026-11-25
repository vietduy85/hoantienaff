<?php

namespace App\Services\Social;

use App\Models\LinkRequest;
use App\Services\CashbackCalculator;

/**
 * Ước tính tiền hoàn khi mua qua link Facebook/Instagram (chỉ hiển thị, KHÔNG ghi sổ).
 *
 * Khuyến mãi chỉ nhân hoa hồng SÀN (hoa hồng người bán giữ nguyên). HH Sàn sau khi nhân:
 *   - không vượt trần tỉ lệ khuyến mãi (mặc định DEFAULT_MAX_RATE = 7,5% giá: đơn thật cho thấy ngành 2,5% ×3 = 7,5%,
 *     còn ngành thời trang 7% chỉ lên 7,5%, KHÔNG phải 21%);
 *   - không thấp hơn HH Sàn của link thường (ngành vốn > trần giữ nguyên);
 *   - cắt trần MAX_PLATFORM_COMMISSION mỗi đơn.
 * Sau đó dùng đúng CashbackCalculator của link thường
 * (trừ 10% thuế, bậc 50/60/70% theo tổng hoa hồng mới / giá) nên không lệch công thức gốc.
 */
class ReelRefundEstimator
{
    public const MAX_PLATFORM_COMMISSION = 40000;

    /** Trần tỉ lệ HH Sàn (%) khi có khuyến mãi Facebook/Instagram, khi Admin chưa nhập trần riêng. */
    public const DEFAULT_MAX_RATE = 7.5;

    public function __construct(private readonly CashbackCalculator $calculator) {}

    /**
     * Thiếu dữ liệu sàn/giá hoặc hệ số không hợp lệ => null (giao diện báo chưa có ước tính, không tự đặt số).
     * Hoa hồng sàn = 0 (Shopee báo thật là 0%, chỉ có hoa hồng người bán) KHÔNG phải thiếu dữ liệu:
     * khuyến mãi nhân vào 0 nên ước tính bằng link Shopee thường.
     */
    public function forLink(LinkRequest $link, ?float $multiplier, ?float $maxRatePercent = self::DEFAULT_MAX_RATE): ?int
    {
        if ($link->platform !== 'Shopee') {
            return null;
        }

        $platform = $link->shopee_commission;
        $price = (float) $link->product_price;

        if ($multiplier === null || $multiplier <= 0 || $platform === null || (float) $platform < 0 || $price <= 0) {
            return null;
        }

        // Người bán: ưu tiên số đã lưu; thiếu thì lấy phần còn lại của tổng hoa hồng gốc.
        $seller = $link->seller_commission !== null
            ? (float) $link->seller_commission
            : max((float) $link->estimated_cashback - (float) $platform, 0);

        return $this->estimate((float) $platform, $seller, $price, $multiplier, $maxRatePercent);
    }

    /** $maxRatePercent = null: không có trần tỉ lệ (chỉ trần 40k/đơn). */
    public function estimate(float $platformCommission, float $sellerCommission, float $price, float $multiplier, ?float $maxRatePercent = self::DEFAULT_MAX_RATE): int
    {
        $boosted = round($platformCommission * $multiplier, 2);
        if ($maxRatePercent !== null && $maxRatePercent > 0) {
            $boosted = min($boosted, round($price * $maxRatePercent / 100, 2));
        }
        // Không thấp hơn link thường, rồi cắt trần 40k/đơn.
        $boosted = min(max($boosted, $platformCommission), (float) self::MAX_PLATFORM_COMMISSION);
        $total = round($boosted + max($sellerCommission, 0), 2);

        return (int) $this->calculator->calculate($total, $price)['user_estimated_cashback'];
    }
}
