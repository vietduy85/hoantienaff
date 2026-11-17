<?php

namespace App\Services\Social;

use App\Models\LinkRequest;
use App\Services\CashbackCalculator;

/**
 * Ước tính tiền hoàn khi mua qua link Facebook/Instagram (chỉ hiển thị, KHÔNG ghi sổ).
 *
 * Khuyến mãi chỉ nhân hoa hồng SÀN (hoa hồng người bán giữ nguyên), sàn sau khi nhân bị cắt trần
 * MAX_PLATFORM_COMMISSION mỗi đơn. Sau đó dùng đúng CashbackCalculator của link thường
 * (trừ 10% thuế, bậc 50/60/70% theo tổng hoa hồng mới / giá) nên không lệch công thức gốc.
 */
class ReelRefundEstimator
{
    public const MAX_PLATFORM_COMMISSION = 40000;

    public function __construct(private readonly CashbackCalculator $calculator) {}

    /**
     * Thiếu dữ liệu sàn/giá hoặc hệ số không hợp lệ => null (giao diện báo chưa có ước tính, không tự đặt số).
     * Hoa hồng sàn = 0 (Shopee báo thật là 0%, chỉ có hoa hồng người bán) KHÔNG phải thiếu dữ liệu:
     * khuyến mãi nhân vào 0 nên ước tính bằng link Shopee thường.
     */
    public function forLink(LinkRequest $link, ?float $multiplier): ?int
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

        return $this->estimate((float) $platform, $seller, $price, $multiplier);
    }

    public function estimate(float $platformCommission, float $sellerCommission, float $price, float $multiplier): int
    {
        $boosted = min(round($platformCommission * $multiplier, 2), (float) self::MAX_PLATFORM_COMMISSION);
        $total = round($boosted + max($sellerCommission, 0), 2);

        return (int) $this->calculator->calculate($total, $price)['user_estimated_cashback'];
    }
}
