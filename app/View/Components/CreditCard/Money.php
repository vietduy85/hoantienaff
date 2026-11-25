<?php

namespace App\View\Components\CreditCard;

use App\Support\CreditCard\CreditCardMoneyFormatter;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\View\Component;

/**
 * MỘT chỗ duy nhất định dạng tiền cho toàn bộ view của Module Thẻ tín dụng.
 *
 * Trước đây mỗi view tự `number_format(...)` với tham số riêng nên "hạn mức",
 * "tổng hạn mức", "tổng chi tiêu" và "cashback" dễ lệch nhau. Component này gom
 * về một quy tắc: tiền VND, phân cách nghìn bằng `.`, không có phần thập phân
 * thừa (mọi mốc hạn mức/trần trong module đều tròn đồng).
 *
 * CHỈ định dạng để hiển thị — không dùng để tính toán. Mọi phép cộng/trừ vẫn
 * thực hiện ở tầng SQL/service bằng `decimal`, không bao giờ qua đây.
 *
 * Hậu tố (`đ` | `nghìn` | ký tự tuỳ chỉnh của user) theo `money_unit` + `money_unit_symbol`
 * của USER ĐANG THAO TÁC (`CreditCardMoneyFormatter`) — DB LUÔN LƯU VND, đây chỉ là CÁCH ĐỌC:
 * - Hậu tố KHÔNG có class riêng: kế thừa cỡ chữ/độ đậm của số tiền đứng cạnh.
 * - Giữa số và hậu tố là `&nbsp;` để hậu tố không rơi xuống dòng riêng trên mobile.
 * - Chỗ gọi KHÔNG tự nối thêm "đ"/"nghìn" (sẽ ra "345.000 đ đ").
 * - Hậu tố rỗng (user xoá ký tự) ⇒ không có phần tử hậu tố, không có `&nbsp;` treo.
 *
 * Trả thẳng HTML (Htmlable) thay vì dựng một view Blade: component này được gọi hàng trăm
 * lần mỗi trang (Báo cáo ~480 lần), dựng view mỗi lần tốn ~0,4 ms. Markup giữ nguyên
 * như partial cũ `credit-card/partials/money.blade.php`.
 *
 * Dùng: `<x-credit-card.money :value="$totalLimit" />`
 */
class Money extends Component
{
    /**
     * @param  mixed  $value  Số tiền (string|int|float|null). `null`/rỗng ⇒ hiển thị 0.
     */
    public function __construct(
        public mixed $value = 0,
    ) {}

    public function render(): Htmlable
    {
        $userId = auth()->id();
        $number = CreditCardMoneyFormatter::number($this->value, $userId);
        $suffix = CreditCardMoneyFormatter::suffix($userId);

        return new HtmlString('<span>'.e($number).($suffix !== '' ? '&nbsp;<span>'.e($suffix).'</span>' : '').'</span>');
    }
}
