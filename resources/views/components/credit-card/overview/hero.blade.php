{{--
    Mobile (< 900px): khối nổi bật "Cashback dự kiến kỳ này" + dải lối tắt.
    Thay cho đầu trang + 4 ô KPI của PC (đúng bản thiết kế).

    - Nút con mắt: ẩn/hiện số tiền trong khối (nhớ bằng localStorage `cc-hide-amounts`),
      chỉ đổi cách HIỂN THỊ, không đổi số liệu.
    - Lối tắt: MỘT hàng, vuốt ngang để xem thêm (4 ô mỗi màn), chấm tròn báo đang ở trang nào.
      Mobile không có dải menu module ở Tổng quan, nên Sổ thu chi (khi đã bật) và Cài đặt
      cũng phải có lối tắt ở đây.
--}}
@props(['summary'])
@php
    $quickLinks = [
        ['href' => route('credit-cards.statements'), 'icon' => 'file', 'label' => 'Sao kê', 'tone' => 'green', 'testid' => 'quick-statements'],
        ['href' => route('credit-cards.reports'), 'icon' => 'chart', 'label' => 'Báo cáo', 'tone' => 'blue', 'testid' => 'quick-reports'],
    ];

    if (auth()->check() && app(\App\Services\CreditCard\CreditCardUserSettingService::class)->cashBookEnabledFor((int) auth()->id())) {
        $quickLinks[] = ['href' => route('credit-cards.cash-book'), 'icon' => 'wallet', 'label' => 'Sổ thu chi', 'tone' => 'green', 'testid' => 'quick-cash-book'];
    }

    $quickLinks[] = ['href' => route('credit-cards.compare'), 'icon' => 'star', 'label' => 'Nên quẹt', 'tone' => 'amber', 'testid' => 'quick-compare'];
    $quickLinks[] = ['href' => route('credit-cards.lookup'), 'icon' => 'search', 'label' => 'Tra cứu', 'tone' => 'violet', 'testid' => 'quick-lookup'];
    // Cài đặt luôn đứng CUỐI.
    $quickLinks[] = ['href' => route('credit-cards.settings'), 'icon' => 'settings', 'label' => 'Cài đặt', 'tone' => 'green', 'testid' => 'quick-settings'];

    $quickPages = (int) ceil(count($quickLinks) / 4);
@endphp
<section class="hero ov-hero" aria-label="Tổng quan" data-testid="overview-hero"
         x-data="{
             hide: (() => { try { return localStorage.getItem('cc-hide-amounts') === '1'; } catch (e) { return false; } })(),
             toggleHide() {
                 this.hide = ! this.hide;
                 try { localStorage.setItem('cc-hide-amounts', this.hide ? '1' : '0'); } catch (e) {}
             },
         }">
    <div class="ov-hero-top">
        <div class="l">Cashback dự kiến kỳ này</div>
        <button type="button" class="ov-eye" @click="toggleHide()" data-testid="hero-toggle-amounts"
                :aria-label="hide ? 'Hiện số tiền' : 'Ẩn số tiền'" aria-label="Ẩn số tiền">
            <x-credit-card.icon name="eye" :size="20" x-show="! hide" />
            <x-credit-card.icon name="eye-off" :size="20" x-show="hide" x-cloak />
        </button>
    </div>
    <div class="v num" x-text="hide ? '••••••' : ccMoneyVnd(ov.summary.expected_cashback)"><x-credit-card.money :value="$summary['expected_cashback']" /></div>
    <div class="ov-stats">
        <div>
            <span class="ic"><x-credit-card.icon name="cart" :size="24" /></span>
            <span class="tx"><small>Chi tiêu</small><b class="num" x-text="hide ? '•••' : ov.summary.total_spend_short">{{ $summary['total_spend_short'] }}</b></span>
        </div>
        <div>
            <span class="ic"><x-credit-card.icon name="coins" :size="24" /></span>
            <span class="tx"><small>Hạn mức</small><b class="num" x-text="hide ? '•••' : ov.summary.total_credit_limit_short">{{ $summary['total_credit_limit_short'] }}</b></span>
        </div>
        <div>
            <span class="ic"><x-credit-card.icon name="card" :size="24" /></span>
            <span class="tx"><small>Số thẻ</small><b class="num" x-text="ov.summary.total_cards">{{ $summary['total_cards'] }}</b></span>
        </div>
    </div>
</section>

<div class="quick-wrap" x-data="{ page: 0 }">
    <nav class="quick" aria-label="Lối tắt" data-testid="overview-quick-links"
         @scroll.debounce.50ms="page = Math.round($el.scrollLeft / Math.max(1, $el.clientWidth))">
        @foreach ($quickLinks as $link)
            <a href="{{ $link['href'] }}" class="tone-{{ $link['tone'] }}" data-testid="{{ $link['testid'] }}">
                <span class="qi"><x-credit-card.icon :name="$link['icon']" :size="28" /></span>{{ $link['label'] }}
            </a>
        @endforeach
    </nav>
    @if ($quickPages > 1)
        <div class="quick-dots" aria-hidden="true">
            @for ($p = 0; $p < $quickPages; $p++)
                <span :class="page === {{ $p }} ? 'on' : ''" @class(['on' => $p === 0])></span>
            @endfor
        </div>
    @endif
</div>
