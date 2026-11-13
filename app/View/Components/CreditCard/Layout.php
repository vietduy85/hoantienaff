<?php

namespace App\View\Components\CreditCard;

use Illuminate\View\Component;
use Illuminate\View\View;

class Layout extends Component
{
    public function __construct(
        public string $title = 'Thẻ tín dụng',
        public string $subtitle = 'Quản lý và theo dõi các thẻ tín dụng của bạn',
        public string $active = 'index',
        // Thanh tiêu đề mobile: mặc định chỉ trang con (active ≠ index) mới có. Trang
        // thuộc nhóm Tổng quan nhưng là trang riêng (lịch sử giao dịch một thẻ) bật tay.
        public ?bool $appbar = null,
        public string $context = 'Thẻ tín dụng',
    ) {}

    public function render(): View
    {
        return view('credit-card.layout');
    }
}
