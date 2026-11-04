{{--
    4 chỉ số (chỉ PC ≥ 900px; mobile dùng hero). Số đọc từ `ov.summary` —
    `CreditCardOverviewService` đã cộng đúng kỳ hiện tại của TỪNG thẻ, nên dưới
    đây KHÔNG in một khoảng ngày chung nào.

    Mỗi số có bản render sẵn ở server (không JS vẫn đọc được) và `x-text` để cập
    nhật sau khi lưu giao dịch. Tiền đi qua `x-credit-card.money` / `ccMoneyVnd()`
    để tôn trọng đơn vị tiền của user.
--}}
@props(['summary'])
<section class="kpis" aria-label="Chỉ số chính" data-testid="overview-summary">
    <div class="panel kpi">
        <div class="kpi-head">Số thẻ đang dùng<span class="kpi-icon" style="background:#EFF8FF;color:#175CD3"><x-credit-card.icon name="card" :size="16" /></span></div>
        <div class="kpi-value num" data-testid="stat-total-cards" x-text="ov.summary.total_cards">{{ $summary['total_cards'] }}</div>
        <div class="kpi-sub attn" x-show="ov.summary.attention_count > 0"
             x-text="ov.summary.attention_count + ' thẻ cần chú ý'"
             @if ($summary['attention_count'] === 0) style="display:none" @endif>{{ $summary['attention_count'] }} thẻ cần chú ý</div>
        @if ($summary['total_cards'] === 0)
            <div class="kpi-sub">Chưa có dữ liệu</div>
        @endif
    </div>

    <div class="panel kpi">
        <div class="kpi-head">Tổng hạn mức<span class="kpi-icon" style="background:#F4F3FF;color:#5925DC"><x-credit-card.icon name="target" :size="16" /></span></div>
        <div class="kpi-value num" data-testid="stat-total-limit" x-text="ccMoneyVnd(ov.summary.total_credit_limit)"><x-credit-card.money :value="$summary['total_credit_limit']" /></div>
        <div class="kpi-sub" x-text="limitUsedLabel()">
            {{ $summary['limit_used_label'] === null ? 'Chưa khai hạn mức' : 'Đã dùng '.$summary['limit_used_label'].'% hạn mức' }}
        </div>
    </div>

    <div class="panel kpi">
        <div class="kpi-head">Chi tiêu kỳ này<span class="kpi-icon" style="background:#FFF6ED;color:#C4320A"><x-credit-card.icon name="trend" :size="16" /></span></div>
        <div class="kpi-value num" data-testid="stat-total-spend" x-text="ccMoneyVnd(ov.summary.total_spend)"><x-credit-card.money :value="$summary['total_spend']" /></div>
        <div class="kpi-sub">Theo kỳ sao kê hiện tại của từng thẻ</div>
    </div>

    <div class="panel kpi highlight">
        <div class="kpi-head">Cashback dự kiến<span class="kpi-icon" style="background:#fff;color:#047857"><x-credit-card.icon name="gift" :size="16" /></span></div>
        <div class="kpi-value num" data-testid="stat-expected-cashback" x-text="ccMoneyVnd(ov.summary.expected_cashback)"><x-credit-card.money :value="$summary['expected_cashback']" /></div>
        <div class="kpi-sub">Theo kỳ sao kê hiện tại của từng thẻ</div>
    </div>
</section>
