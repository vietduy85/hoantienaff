{{--
    Mobile (< 900px): khối nổi bật "Cashback dự kiến kỳ này" + 4 lối tắt.
    Thay cho đầu trang + 4 ô KPI của PC (đúng bản thiết kế).
--}}
@props(['summary'])
<section class="hero" aria-label="Tổng quan" data-testid="overview-hero">
    <div class="l">Cashback dự kiến kỳ này</div>
    <div class="v num" x-text="ccMoneyVnd(ov.summary.expected_cashback)"><x-credit-card.money :value="$summary['expected_cashback']" /></div>
    <div class="grid">
        <div><small>Chi tiêu</small><b class="num" x-text="ov.summary.total_spend_short">{{ $summary['total_spend_short'] }}</b></div>
        <div><small>Hạn mức</small><b class="num" x-text="ov.summary.total_credit_limit_short">{{ $summary['total_credit_limit_short'] }}</b></div>
        <div><small>Số thẻ</small><b class="num" x-text="ov.summary.total_cards + ' thẻ'">{{ $summary['total_cards'] }} thẻ</b></div>
    </div>
</section>

<nav class="quick" aria-label="Lối tắt">
    <a href="{{ route('credit-cards.statements') }}"><span><x-credit-card.icon name="file" :size="20" /></span>Sao kê</a>
    <a href="{{ route('credit-cards.reports') }}"><span><x-credit-card.icon name="chart" :size="20" /></span>Báo cáo</a>
    <a href="{{ route('credit-cards.compare') }}"><span><x-credit-card.icon name="star" :size="20" /></span>Nên quẹt</a>
    <a href="{{ route('credit-cards.lookup') }}"><span><x-credit-card.icon name="search" :size="20" /></span>Tra cứu</a>
    {{-- Mobile không có dải menu module ở Tổng quan, nên Sổ thu chi (khi đã bật) và Cài đặt cũng phải có lối tắt ở đây. --}}
    @if (auth()->check() && app(\App\Services\CreditCard\CreditCardUserSettingService::class)->cashBookEnabledFor((int) auth()->id()))
        <a href="{{ route('credit-cards.cash-book') }}" data-testid="quick-cash-book"><span><x-credit-card.icon name="wallet" :size="20" /></span>Sổ thu chi</a>
    @endif
    <a href="{{ route('credit-cards.settings') }}" data-testid="quick-settings"><span><x-credit-card.icon name="settings" :size="20" /></span>Cài đặt</a>
</nav>
