{{-- Một dòng sản phẩm Best Seller. Biến: $p, $rank (0-based), $money, $showCategory (bảng chung mọi ngành). --}}
<li class="flex gap-3 px-4 py-3" data-testid="best-seller-item">
    <span class="w-6 shrink-0 pt-1 text-sm font-bold {{ $rank < 3 ? 'text-emerald-700' : 'text-gray-400' }}">{{ $rank + 1 }}</span>
    @if ($p->image)
        <img src="{{ $p->image }}" alt="" loading="lazy" referrerpolicy="no-referrer"
             class="w-16 h-16 shrink-0 rounded-lg object-cover bg-gray-100 border border-gray-100">
    @else
        <span class="w-16 h-16 shrink-0 rounded-lg bg-gray-100 border border-gray-100 inline-flex items-center justify-center text-gray-400" aria-hidden="true">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 5h18v14H3z M3 15l5-5 5 5 3-3 5 5"/></svg>
        </span>
    @endif
    <div class="flex-1 min-w-0 space-y-1.5">
        @if ($p->url)
            <a href="{{ $p->url }}" target="_blank" rel="noopener noreferrer" class="block text-sm font-medium text-gray-900 line-clamp-2 hover:text-emerald-700 hover:underline">{{ $p->item_name ?: 'Sản phẩm #'.$p->item_id }}</a>
        @else
            <p class="text-sm font-medium text-gray-900 line-clamp-2">{{ $p->item_name ?: 'Sản phẩm #'.$p->item_id }}</p>
        @endif
        <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500">
            <span class="whitespace-nowrap">TB/đơn <b class="text-gray-900">{{ $money($p->avg) }}</b></span>
            <span class="whitespace-nowrap"><b class="text-gray-900">{{ number_format($p->orders, 0, ',', '.') }}</b> lượt mua</span>
            <span class="whitespace-nowrap"><b class="text-gray-900">{{ number_format($p->buyers, 0, ',', '.') }}</b> người mua</span>
            @if ($showCategory ?? false)
                <span class="whitespace-nowrap px-1.5 rounded-full bg-emerald-50 text-emerald-800">{{ trim((string) $p->category) !== '' ? $p->category : \App\Http\Controllers\Admin\BestSellerController::UNCATEGORIZED }}</span>
            @endif
            <span class="whitespace-nowrap px-1.5 rounded-full bg-gray-100 text-gray-600">{{ $p->platform }}</span>
        </div>
    </div>
</li>
