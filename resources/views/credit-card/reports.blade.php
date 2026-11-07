{{--
    /thetindung/bao-cao — Báo cáo chi tiêu (bản thiết kế bao-cao.html).

    Đã có báo cáo ⇒ controller mở luôn báo cáo mới nhất (`report-show`). View này
    chỉ còn hai trạng thái rỗng: chưa có thẻ, hoặc chưa tạo báo cáo nào.

    Báo cáo đã lưu là CẤU HÌNH (tên + kiểu + thẻ) lưu trong DB theo tài khoản; số
    liệu tính lại từ giao dịch mỗi lần mở — xem `CreditCardReportService`.
--}}
<x-credit-card.layout
    title="Báo cáo"
    subtitle="Lưu các góc nhìn chi tiêu và mở lại bất cứ lúc nào."
    active="reports">
    @if ($hasCards)
        <x-slot name="appbarAction">
            <a href="{{ route('credit-cards.reports.create') }}" class="icon-btn" aria-label="Tạo báo cáo"
               style="background:var(--accent);border-color:var(--accent);color:#fff">
                <x-credit-card.icon name="plus" :size="20" />
            </a>
        </x-slot>
    @endif

    <x-credit-card.report-shell :saved="$savedReports" :profile-count="$profileCount" :can-create="$hasCards">
        @if (! $hasCards)
            <div class="panel empty" data-testid="reports-no-cards">
                <p style="margin:0;font-size:16px;font-weight:600;color:var(--ink)">Chưa có thẻ để lập báo cáo</p>
                <p style="margin:6px 0 0">Thêm thẻ tín dụng trước, rồi quay lại tạo báo cáo chi tiêu.</p>
                <a href="{{ route('credit-cards.manage') }}" class="btn btn-primary" style="margin-top:14px">Quản lý thẻ</a>
            </div>
        @else
            <div class="panel empty" data-testid="reports-empty">
                <p style="margin:0;font-size:16px;font-weight:600;color:var(--ink)">Bạn chưa tạo báo cáo nào</p>
                <p style="margin:6px 0 0">Tạo báo cáo để theo dõi chi tiêu theo thẻ hoặc theo danh mục. Bấm “Tạo báo cáo” để bắt đầu.</p>
                <a href="{{ route('credit-cards.reports.create') }}" class="btn btn-primary" style="margin-top:14px">
                    <x-credit-card.icon name="plus" :size="16" />Tạo báo cáo
                </a>
            </div>
        @endif
    </x-credit-card.report-shell>
</x-credit-card.layout>
