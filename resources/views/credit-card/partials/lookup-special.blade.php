{{--
    Điều kiện hoàn tiền đặc biệt của một thẻ (trang Tra cứu). `$special` =
    `special` của `cardPayload()`; null ⇒ "—".
--}}
@if (($special ?? null) === null)
    —
@else
    @foreach ($special['conditions'] as $condition)
        <span style="display:block">
            {{ $condition['label'] }} ≥ {{ \App\Support\CreditCard\CreditCardMoneyFormatter::compact($condition['min_spend']) }}
            <span @class(['pill', 'pill-ok' => $condition['met'], 'pill-warn' => ! $condition['met']]) style="font-size:11px;padding:1px 7px">{{ $condition['met'] ? 'Đã đạt' : 'Thiếu '.\App\Support\CreditCard\CreditCardMoneyFormatter::compact($condition['remaining']) }}</span>
        </span>
    @endforeach
@endif
