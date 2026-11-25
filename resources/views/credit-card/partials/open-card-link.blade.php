{{--
    Link "Mở thẻ online" của một thẻ đề xuất (trang Lựa chọn thẻ). Chỉ render khi người xem được
    thấy nút ($openCard khác null); chỉ hiện khi admin đã bật link cho mẫu thẻ đó.
    Tham số: $tid — biểu thức JS ra id mẫu thẻ; $show — biểu thức JS điều kiện thêm (vd. chưa sở hữu).
--}}
@if ($openCard ?? null)
    <a class="oc-link" x-show="({{ $show ?? 'true' }}) && onlineUrl({{ $tid }})" x-cloak
       :href="onlineUrl({{ $tid }})" target="_blank" rel="noopener noreferrer" @click.stop
       data-testid="open-card-online">
        Mở thẻ online
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3h7v7"/><path d="M10 14 21 3"/><path d="M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5"/></svg>
    </a>
@endif
