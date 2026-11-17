{{--
    Nút "Lưu ý" màu cam — mở popup lưu ý chính sách hoàn tiền của thẻ
    (xem `x-credit-card.notice-modal`, phải có trên trang). Tự ẩn khi thẻ không có lưu ý.

    `card`: BIỂU THỨC JS (Alpine) trả về id thẻ, vd. "row.card_id" hoặc "12".
    `extra`: điều kiện hiển thị thêm (biểu thức JS), mặc định "true".
--}}
@props(['card', 'extra' => 'true'])
<button type="button"
        x-show="({{ $extra }}) && ccHasNotice({{ $card }})" x-cloak
        @click.stop.prevent="ccShowNotice({{ $card }})"
        data-testid="policy-notice-button"
        {{ $attributes->merge(['style' => 'display:inline-flex;align-items:center;gap:4px;border:0;border-radius:999px;background:#f97316;color:#fff;font-size:12px;font-weight:700;line-height:1;padding:6px 10px;cursor:pointer;white-space:nowrap']) }}>
    <span aria-hidden="true">📌</span> Lưu ý
</button>
