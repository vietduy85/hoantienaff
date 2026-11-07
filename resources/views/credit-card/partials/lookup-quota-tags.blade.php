{{--
    Thẻ quota danh mục của một thẻ (trang Tra cứu): "Danh mục · còn X" / "hết".
    `$quotas` = `quotas[]` của `CreditCardOverviewPageService::cardPayload()` (số server
    tính). Danh mục không có trần riêng ghi tỷ lệ hoàn thay cho số còn lại.
--}}
@php $quotas = $quotas ?? []; @endphp
@if (count($quotas) === 0)
    <span class="muted" style="font-size:12px">Chưa có danh mục hoàn tiền</span>
@else
    <div class="lk-qtags">
        @foreach ($quotas as $q)
            <span @class(['lk-qtag', 'full' => $q['is_exhausted']])>
                {{ $q['label'] }}@if ($q['rate']) <b>{{ $q['rate'] }}</b>@endif ·
                @if ($q['is_exhausted'])
                    hết
                @elseif ($q['remaining'] !== null)
                    còn {{ \App\Support\CreditCard\CreditCardMoneyFormatter::compact($q['remaining']) }}
                @else
                    không trần riêng
                @endif
            </span>
        @endforeach
    </div>
@endif
