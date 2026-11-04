{{--
    Đầu trang Tổng quan (chỉ PC ≥ 900px; mobile dùng hero).
    "Thêm thẻ" chỉ là link sang Quản lý thẻ — việc thêm thẻ vẫn chỉ ở đó.
--}}
@props(['updated'])
<div class="page-head">
    <div>
        <h1>Tổng quan thẻ tín dụng</h1>
        <p>Số liệu tính theo kỳ sao kê hiện tại của từng thẻ · Cập nhật <span class="num" x-text="ov.updated_label">{{ $updated }}</span></p>
    </div>
    <div class="actions">
        <a href="{{ route('credit-cards.reports') }}" class="btn" data-testid="overview-export-link">
            <x-credit-card.icon name="download" :size="16" />Xuất báo cáo
        </a>
        <a href="{{ route('credit-cards.manage') }}" class="btn" data-testid="overview-manage-cards-link">
            <x-credit-card.icon name="plus" :size="16" />Thêm thẻ
        </a>
    </div>
</div>
