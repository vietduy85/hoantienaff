<div style="font-family:Arial,sans-serif;font-size:15px;color:#1f2937;line-height:1.6;max-width:560px">
    <p>Xin chào,</p>
    @if ($deletionRequest->status === \App\Models\DataDeletionRequest::COMPLETED)
        <p>Yêu cầu <strong>{{ $deletionRequest->reference }}</strong> ({{ $deletionRequest->platformLabel() }}) đã được xử lý xong.</p>
        <p>Dữ liệu Facebook/Instagram liên quan đến tài khoản của bạn tại HoanTienPro.VN đã được xóa hoặc vô hiệu hóa theo yêu cầu. Dữ liệu ví, đơn hàng và giao dịch được giữ lại theo chính sách lưu trữ vì nghĩa vụ đối soát và kế toán.</p>
    @else
        <p>Yêu cầu <strong>{{ $deletionRequest->reference }}</strong> chưa thể thực hiện.</p>
        @if ($deletionRequest->admin_note)
            <p>Lý do: {{ $deletionRequest->admin_note }}</p>
        @endif
        <p>Nếu cần hỗ trợ thêm, vui lòng gửi yêu cầu mới tại trang /data-deletion hoặc liên hệ qua email hỗ trợ.</p>
    @endif
</div>
