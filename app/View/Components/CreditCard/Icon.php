<?php

namespace App\View\Components\CreditCard;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\View\Component;

/**
 * Icon nét của module Thẻ tín dụng (bộ icon của bản thiết kế "Tổng quan").
 *
 * Dùng: <x-credit-card.icon name="plus" :size="18" />
 * Inline SVG thay vì sprite `<use href>` để mỗi icon tự đứng được trong bất kỳ
 * component nào, không phụ thuộc một sprite phải in sẵn ở đầu trang.
 *
 * Trả thẳng HTML thay vì dựng view Blade (trước là component ẩn danh `components/credit-card/icon`):
 * Tổng quan in ~90 icon, dựng view mỗi lần tốn ~0,4 ms. Markup giữ nguyên như bản Blade cũ.
 * HTML dựng LÚC IN (toHtml) vì attribute (class, style…) chỉ được gán sau khi render() chạy.
 */
class Icon extends Component
{
    private const PATHS = [
        'plus' => '<path d="M12 5v14M5 12h14" stroke-width="2.4"/>',
        'grid' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'file' => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9zM14 3v6h6M8 13h8M8 17h5"/>',
        'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'star' => '<path d="M12 3l2.5 5.5L20 9l-4 4 1 6-5-3-5 3 1-6-4-4 5.5-.5z"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'card' => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
        'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/>',
        'trend' => '<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>',
        'gift' => '<path d="M20 12v9H4v-9M2 7h20v5H2zM12 21V7M12 7H7.5a2.5 2.5 0 1 1 0-5C11 2 12 7 12 7zM12 7h4.5a2.5 2.5 0 1 0 0-5C13 2 12 7 12 7z"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'cal' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'check' => '<path d="M5 12l5 5L20 7" stroke-width="2.4"/>',
        'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
        'download' => '<path d="M12 3v12M7 10l5 5 5-5M5 21h14"/>',
        'bulb' => '<path d="M9 18h6M10 22h4M12 2a7 7 0 0 0-4 12.7V17h8v-2.3A7 7 0 0 0 12 2z"/>',
        'x' => '<path d="M6 6l12 12M18 6 6 18" stroke-width="2.2"/>',
        'back' => '<path d="m15 18-6-6 6-6"/>',
        'upload' => '<path d="M12 15V3M7 8l5-5 5 5M5 21h14"/>',
        'bell' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/>',
        'chev' => '<path d="m6 9 6 6 6-6"/>',
        'wallet' => '<path d="M20 7H4a1 1 0 0 0-1 1v11a1 1 0 0 0 1 1h16a1 1 0 0 0 1-1V8a1 1 0 0 0-1-1zM16 13h2M3 7l12-4 2 4"/>',
        'settings' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
        'cart' => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.7 12.4a1.5 1.5 0 0 0 1.5 1.1h8.9a1.5 1.5 0 0 0 1.5-1.1L21.5 7H6"/>',
        'coins' => '<ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v4c0 1.7 3.1 3 7 3s7-1.3 7-3V6M5 10v4c0 1.7 3.1 3 7 3s7-1.3 7-3v-4M5 14v4c0 1.7 3.1 3 7 3s7-1.3 7-3v-4"/>',
        'eye' => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'shield' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.2-8 9-4.6-.8-8-4.5-8-9V6z"/>',
        'bag' => '<path d="M5 8h14l-1 13H6zM9 8V6a3 3 0 0 1 6 0v2"/>',
        'food' => '<path d="M7 3v8M4 3v5a3 3 0 0 0 6 0V3M7 11v10M17 21V3c-2 1.5-3 4-3 7v3h3"/>',
        'fuel' => '<path d="M4 21V5a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v16M3 21h12M4 10h10M14 8l3 3v6a1.5 1.5 0 0 0 3 0V9l-3-3"/>',
        'plane' => '<path d="M21 3 3 10.5l7 2.5 2.5 7zM10 13l5-5"/>',
        'heart' => '<path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"/>',
        'book' => '<path d="M4 4h6a2 2 0 0 1 2 2v14a2 2 0 0 0-2-2H4zM20 4h-6a2 2 0 0 0-2 2v14a2 2 0 0 1 2-2h6z"/>',
        'bolt' => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
        'pencil' => '<path d="M4 20h4L19 9l-4-4L4 16zM14 6l4 4"/>',
        'trash' => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
        'lock' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'filter' => '<path d="M4 4h16l-6 8v6l-4 2v-8z"/>',
        'sort' => '<path d="M7 4v16M3 8l4-4 4 4M17 20V4M13 16l4 4 4-4"/>',
        'eye-off' => '<path d="M3 3l18 18M10.6 5.1A10.4 10.4 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-3.2 4.1M6.6 6.6A17.4 17.4 0 0 0 2 12s3.6 7 10 7a9.8 9.8 0 0 0 5.4-1.6M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
    ];

    public function __construct(
        public mixed $name,
        public mixed $size = 18,
    ) {}

    public function render(): Htmlable
    {
        $icon = $this;

        return new class($icon) implements Htmlable
        {
            public function __construct(private Icon $icon) {}

            public function toHtml(): string
            {
                return $this->icon->svg();
            }
        };
    }

    public function svg(): string
    {
        return '<svg width="'.e($this->size).'" height="'.e($this->size).'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'."\n"
            .'     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" '.e($this->attributes).'>'
            .(self::PATHS[$this->name] ?? '').'</svg>'."\n";
    }
}
