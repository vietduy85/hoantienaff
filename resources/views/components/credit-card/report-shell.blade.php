{{--
    Khung trang Báo cáo theo bản thiết kế bao-cao.html: cột trái "Báo cáo đã lưu"
    (mỗi mục là link sang trang kết quả), cột phải là nội dung (`$slot`): trang
    kết quả, form tạo/sửa hoặc trạng thái rỗng. Mobile: danh sách thành dải cuộn
    ngang phía trên nội dung.

    Báo cáo đã lưu là CẤU HÌNH (tên + kiểu + thẻ) lưu trong DB theo tài khoản; số
    liệu tính lại mỗi lần mở nên danh sách không in tổng tiền.

    Props:
      saved        — Collection<Report> (đã withCount('cards'))
      current      — id báo cáo đang mở (null = không có)
      profileCount — số bộ chi tiêu đã lưu (dùng ở Lựa chọn thẻ › Tối ưu)
      editing      — đang ở form tạo/sửa (không đánh dấu mục nào)
      canCreate    — có thẻ để tạo báo cáo
--}}
@props(['saved', 'current' => null, 'profileCount' => 0, 'editing' => false, 'canCreate' => true])

<div class="page-head">
    <div>
        <h1>Báo cáo</h1>
        <p>Tạo báo cáo theo thẻ hoặc danh mục, lưu lại để xem nhanh và xuất Excel</p>
    </div>
    @if ($canCreate)
        <div class="actions">
            <a href="{{ route('credit-cards.reports.create') }}" class="btn btn-primary" data-testid="create-report-link">
                <x-credit-card.icon name="plus" :size="16" />Tạo báo cáo
            </a>
        </div>
    @endif
</div>

@if (session('status') === 'report-created')
    <div class="notice" role="status" data-testid="report-status">Đã tạo báo cáo.</div>
@elseif (session('status') === 'report-updated')
    <div class="notice" role="status" data-testid="report-status">Đã cập nhật báo cáo.</div>
@elseif (session('status') === 'report-deleted')
    <div class="notice" role="status" data-testid="report-status">Đã xoá báo cáo.</div>
@endif

<div class="rp-split">
    <section class="panel rp-saved" aria-labelledby="rp-saved-h">
        <h2 class="eyebrow" id="rp-saved-h">Báo cáo đã lưu · <span>{{ $saved->count() }}</span></h2>

        @if ($saved->isEmpty())
            <div class="empty" style="padding:16px 8px">Chưa có báo cáo nào.</div>
        @else
            <div class="rp-saved-list" data-testid="reports-list">
                @foreach ($saved as $item)
                    <a href="{{ route('credit-cards.reports.show', ['report' => $item->id]) }}"
                       class="rp-saved-item"
                       data-testid="report-open-{{ $item->id }}"
                       @if (! $editing && (int) $current === (int) $item->id) aria-current="true" @endif>
                        <span class="n">{{ $item->name }}</span>
                        <span class="m" data-testid="report-type-label-{{ $item->id }}">{{ $item->type === \App\Models\CreditCard\Report::TYPE_BY_CATEGORY ? 'Theo danh mục' : 'Theo thẻ' }} · {{ $item->cards_count }} thẻ</span>
                    </a>
                @endforeach
            </div>
        @endif

        @if ($canCreate)
            <a href="{{ route('credit-cards.reports.create') }}" class="btn rp-new" @if ($editing && $current === null) aria-current="true" @endif>
                <x-credit-card.icon name="plus" :size="16" />Tạo báo cáo
            </a>
        @endif

        <div class="foot">
            Bộ chi tiêu đã lưu: <b style="color:var(--ink)" data-testid="spending-profile-count">{{ $profileCount }}</b> · dùng trong
            <a href="{{ route('credit-cards.compare', ['tab' => 'optimize']) }}" class="link" style="font-weight:600">Tối ưu thẻ</a>
        </div>
    </section>

    <div class="rp-right">
        {{ $slot }}
    </div>
</div>
