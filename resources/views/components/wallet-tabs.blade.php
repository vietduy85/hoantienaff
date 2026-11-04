{{-- Thanh tab chung cho nhóm "Đơn & Ví": Ví tiền · Đơn hàng · Giới thiệu · Tài khoản (STK). --}}
@php
    $walletTabs = [
        ['label' => 'Ví tiền', 'href' => route('wallet.index'), 'active' => request()->routeIs('wallet.*')],
        ['label' => 'Đơn hàng', 'href' => route('orders.index'), 'active' => request()->routeIs('orders.*')],
        ['label' => 'Giới thiệu', 'href' => route('referrals.index'), 'active' => request()->routeIs('referrals.*')],
        ['label' => 'Tài khoản & STK', 'short' => 'Tài khoản', 'href' => route('profile.edit'), 'active' => request()->routeIs('profile.*')],
    ];
@endphp
<div class="flex lg:inline-flex gap-1 p-1 rounded-xl bg-emerald-100/70 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" data-testid="wallet-tabs">
    @foreach ($walletTabs as $tab)
        <a href="{{ $tab['href'] }}"
           @if ($tab['active']) aria-current="page" @endif
           class="flex-1 lg:flex-none shrink-0 h-9 px-3 lg:px-5 rounded-lg text-[13px] font-semibold flex items-center justify-center whitespace-nowrap transition-colors {{ $tab['active'] ? 'bg-white text-emerald-700 shadow-sm' : 'text-emerald-800/70 hover:text-emerald-800' }}">
            @isset($tab['short'])
                <span class="sm:hidden">{{ $tab['short'] }}</span><span class="hidden sm:inline">{{ $tab['label'] }}</span>
            @else
                {{ $tab['label'] }}
            @endisset
        </a>
    @endforeach
</div>
