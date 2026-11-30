# Tốc độ web trước khi chuyển máy chủ (mốc so sánh)

Đo ngày **30/11/2026, 09:23** (sáng thứ Hai) trên máy chủ cũ, ngay trước khi chuyển sang Dell OptiPlex 7020.
Sau khi chuyển, chạy lại **đúng cùng lệnh** (xem mục "Đo lại") rồi so với bảng dưới.

## Điều kiện đo

| Mục | Giá trị |
|---|---|
| Máy | DESKTOP-PP12DVC: Intel i5-4570 (4 nhân, 3,2 GHz), RAM 16 GB (lúc đo còn trống 1,6 GB), SSD |
| Tải CPU | 23% lúc bắt đầu, 19% lúc kết thúc (bot Reels, queue, UltraViewer, McAfee vẫn chạy như thường) |
| Code | commit `ffa005e` (nhánh `menu-tai-khoan-v2`) |
| Tài khoản đo | User 5 (Admin): 20 thẻ, 210 giao dịch. Đây là tài khoản nhiều dữ liệu nhất trong số tài khoản Admin |
| Cách đo | `scripts/perf/measure-pages.ps1`: mỗi trang 1 lượt khởi động (bỏ) + 7 lượt đo, chỉ GET, phiên đăng nhập tạm được xóa sau khi đo |
| Số liệu gốc | `baseline_2026-11-30_may-cu_summary.csv`, `baseline_2026-11-30_may-cu_raw.csv` |

**Hai cột cần đọc:**
- **Máy chủ xử lý**: thời gian đến byte đầu tiên (TTFB) khi gọi thẳng `127.0.0.1`. Đây là thời gian PHP và MySQL tạo trang. **Cột này sẽ thay đổi khi đổi CPU.**
- **Người dùng chờ**: TTFB khi đi qua Cloudflare thật (IP Cloudflare, bỏ qua file hosts). Bằng thời gian máy chủ xử lý cộng khoảng 160–190 ms đường tunnel.

Mọi số là **trung vị (median)** của 7 lần đo, đơn vị ms. Cột p90 cho thấy lần chậm.

## Kết quả

| Nhóm | Trang | Máy chủ xử lý | p90 | Người dùng chờ | p90 | Dung lượng HTML |
|---|---|---:|---:|---:|---:|---:|
| Công khai | Trang chủ (khách) | 26 | 29 | 189 | 226 | 21 KB |
| Công khai | So sánh giá | 29 | 333 | 191 | 206 | 13 KB |
| Công khai | Tin khuyến mãi | 44 | 160 | 222 | 233 | 36 KB |
| Hoàn tiền | Dashboard | 112 | 130 | 276 | 352 | 202 KB |
| Hoàn tiền | Ví | 85 | 88 | 263 | 274 | 208 KB |
| Hoàn tiền | Đơn hàng | 129 | 133 | 306 | 518 | 270 KB |
| Thẻ tín dụng | **Tổng quan** `/thetindung` | **349** | 361 | **537** | 592 | 688 KB |
| Thẻ tín dụng | API tổng quan (JSON) | 227 | 295 | 401 | 439 | 48 KB |
| Thẻ tín dụng | **Quản lý thẻ** | **329** | 405 | **491** | 519 | 673 KB |
| Thẻ tín dụng | Sao kê | 250 | 351 | 409 | 463 | 836 KB |
| Thẻ tín dụng | Sổ thu chi | 95 | 435 | 264 | 293 | 243 KB |
| Thẻ tín dụng | Báo cáo | 220 | 280 | 388 | 415 | 251 KB |
| Thẻ tín dụng | So sánh thẻ | 196 | 210 | 372 | 381 | 593 KB |
| Thẻ tín dụng | **Tra cứu** | **318** | 387 | **475** | 522 | 333 KB |
| Thẻ tín dụng | Chính sách | 108 | 151 | 279 | 328 | 251 KB |
| Quản trị | Người dùng | 167 | 192 | 348 | 631 | 511 KB |
| Quản trị | Yêu cầu rút tiền | 84 | 101 | 270 | 654 | 235 KB |
| Quản trị | **Đồng bộ đơn** | **372** | 388 | **567** | 862 | 325 KB |
| Quản trị | Thống kê truy cập | 127 | 145 | 296 | 303 | 190 KB |

**Không đo:** **tạo link** (POST). Thao tác này tạo dữ liệu thật và gọi Shopee/AddLiveTag. Lần đo 18/11 cho kết quả khoảng 1 giây, trong đó khoảng 930 ms là chờ dịch vụ bên ngoài, nên gần như không đổi khi đổi máy.

## Nhận xét

1. **Trang nặng nhất là các trang thẻ tín dụng và trang Đồng bộ đơn.** Máy chủ mất 300–370 ms; người dùng chờ khoảng 0,5 giây.
2. **Đường Cloudflare cộng thêm khoảng 160–190 ms** cho mọi trang. Phần này không đổi khi đổi máy.
3. **HTML của các trang thẻ rất lớn**: Sao kê 836 KB, Tổng quan 688 KB, Quản lý thẻ 673 KB (trước khi nén).
   - Apache có nén (deflate), nên số byte truyền đi thực tế nhỏ hơn.
   - Nhưng trình duyệt điện thoại vẫn phải dựng trang lớn như vậy.
   - Giảm kích thước HTML là việc tối ưu đáng làm, độc lập với chuyện đổi máy.
4. Một số lần p90 cao bất thường (So sánh giá 333 ms, Sổ thu chi 435 ms, Rút tiền 654 ms qua Cloudflare) là do máy đang bận việc nền lúc đó. Hãy so bằng **median**.

## Dự đoán trên 7020 (i5-14500), để kiểm chứng

Đây là ước tính, chưa đo. Tốc độ đơn nhân nhanh hơn khoảng 2,2–2,5 lần, nên cột **"Máy chủ xử lý"** dự kiến giảm còn khoảng **40–45%**:

| Trang | Hiện tại (máy chủ / người dùng) | Dự kiến 7020 (máy chủ / người dùng) |
|---|---|---|
| Tổng quan thẻ | 349 / 537 | ~140–160 / ~330–350 |
| Quản lý thẻ | 329 / 491 | ~130–150 / ~300–330 |
| Đồng bộ đơn | 372 / 567 | ~150–170 / ~340–360 |
| Ví | 85 / 263 | ~35–40 / ~210–230 |

Nếu số đo thật trên 7020 chậm hơn dự kiến nhiều, cần kiểm tra:
- chế độ nguồn (High performance);
- tiến trình PHP có bị Windows đẩy sang nhân E không;
- RAM còn trống;
- OPcache đã bật.

## Đo lại (sau khi chuyển, trên 7020)

```
cd C:\xampp\htdocs\hoantienaff
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\perf\measure-pages.ps1 -Runs 7 -Target both
```

- Kết quả nằm ở `storage\app\perf\perf_<tên máy>_<thời gian>_summary.csv`. So cột `TtfbMed` với `baseline_2026-11-30_may-cu_summary.csv`.
- Nên đo vào **cùng khung giờ** (sáng ngày thường) và **cùng tài khoản** (`-UserId 5`, mặc định), khi bot Reels và queue đang chạy bình thường.
