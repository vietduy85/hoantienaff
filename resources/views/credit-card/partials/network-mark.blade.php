{{--
    Biểu tượng mạng thẻ (Visa / Mastercard / JCB) ở góc phải hình thẻ minh họa.
    Chỉ để trang trí, suy ra từ tên thẻ nên $network có thể là null (không vẽ gì).
    Biến: $network = 'visa' | 'mastercard' | 'jcb' | null
--}}
@switch($network ?? null)
    @case('visa')
        <svg width="40" height="14" viewBox="0 0 40 14" aria-hidden="true"><text x="40" y="12" text-anchor="end" font-family="Arial, Helvetica, sans-serif" font-size="15" font-weight="800" font-style="italic" fill="#fff" letter-spacing="-0.5">VISA</text></svg>
        @break
    @case('mastercard')
        <svg width="34" height="22" viewBox="0 0 34 22" aria-hidden="true"><circle cx="12" cy="11" r="10" fill="#EB001B"/><circle cx="22" cy="11" r="10" fill="#F79E1B" fill-opacity=".92"/><path d="M17 3.2a10 10 0 0 1 0 15.6 10 10 0 0 1 0-15.6z" fill="#FF5F00"/></svg>
        @break
    @case('jcb')
        <svg width="36" height="22" viewBox="0 0 36 22" aria-hidden="true"><rect x="1" y="1" width="10" height="20" rx="4" fill="#0E4C96"/><rect x="13" y="1" width="10" height="20" rx="4" fill="#E60012"/><rect x="25" y="1" width="10" height="20" rx="4" fill="#00A651"/><text x="6" y="14.5" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="8" font-weight="800" fill="#fff">J</text><text x="18" y="14.5" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="8" font-weight="800" fill="#fff">C</text><text x="30" y="14.5" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="8" font-weight="800" fill="#fff">B</text></svg>
        @break
@endswitch
