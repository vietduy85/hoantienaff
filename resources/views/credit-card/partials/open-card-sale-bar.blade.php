{{--
    Thanh "Liên hệ Sale" CHUNG ở cuối danh sách thẻ đề xuất (mobile: dính trên thanh menu dưới).
    Tham số: $names — biểu thức JS ra mảng tên các thẻ đề xuất CHƯA sở hữu (để khách chọn trong popup).
--}}
@if (($openCard ?? null) && ($openCard['sale'] ?? null))
    <div class="oc-bar" x-show="({{ $names }}).length" x-cloak data-testid="open-card-sale-bar">
        <div style="flex:1;min-width:0">
            <b>Cần tư vấn mở thẻ?</b>
            <span>Sale hỗ trợ mở các thẻ ở trên — gọi hoặc nhắn Zalo, báo tên thẻ bạn chọn.</span>
        </div>
        <button type="button" class="oc-btn" @click="openSale({{ $names }})">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/></svg>
            Liên hệ Sale
        </button>
    </div>
@endif
