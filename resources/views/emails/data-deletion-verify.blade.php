<div style="font-family:Arial,sans-serif;font-size:15px;color:#1f2937;line-height:1.6;max-width:560px">
    <p>Xin chào,</p>
    <p>HoanTienPro.VN đã nhận được yêu cầu xóa dữ liệu / ngắt kết nối <strong>{{ $deletionRequest->platformLabel() }}</strong>
        gửi từ email này. Mã yêu cầu: <strong>{{ $deletionRequest->reference }}</strong>.</p>
    <p>Để xác nhận bạn là người gửi, hãy bấm vào nút bên dưới (liên kết có hiệu lực {{ $ttlHours }} giờ):</p>
    <p><a href="{{ $verifyUrl }}" style="display:inline-block;background:#10b981;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:bold">Xác minh yêu cầu</a></p>
    <p style="font-size:13px;color:#6b7280">Nếu bạn không gửi yêu cầu này, hãy bỏ qua email — sẽ không có dữ liệu nào bị xóa. Chúng tôi chỉ xử lý sau khi bạn xác minh và quản trị viên kiểm tra.</p>
</div>
