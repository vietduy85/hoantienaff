# Bot đăng comment Reels (HoanTien)

Bot lấy hàng chờ comment Reels từ HoanTien và đăng bằng **trình duyệt thật** (Playwright điều khiển Edge/Chrome có sẵn),
dưới tên Page. Không dùng Meta API, không cần xác minh doanh nghiệp.

> ⚠️ Facebook không cho phép thao tác tự động trên giao diện. Bot được giới hạn để giảm rủi ro (chỉ Reels trong Kho,
> nhịp chậm, tối đa N comment/ngày, gặp checkpoint là dừng) nhưng **không loại bỏ được rủi ro** bị chặn tính năng
> hoặc hạn chế Page. Luôn có thể quay về **Đăng tay** trên trang Hàng chờ.

## Cài đặt (1 lần)

```bash
cd tools/reel-bot
npm install
copy .env.example .env      # rồi sửa .env
npm run login               # đăng nhập Facebook, chuyển sang Page, đóng cửa sổ
```

- `REEL_BOT_TOKEN`: Admin → **Hàng chờ Reels / Cấu hình Bot** → *Tạo mã bot* (mã chỉ hiện 1 lần).
- `FB_PAGE_NAME`: tên Page đúng như trên Facebook. Bot chỉ gửi khi ô bình luận đứng tên Page này.
  Chỉ là giá trị ban đầu: tên Page lưu trên web (Cấu hình Bot) được ưu tiên.
- Thư mục `profile/` (hồ sơ `default`) và `profiles/` (các hồ sơ khác) chứa cookie đăng nhập: **không chia sẻ, không commit** (đã có trong .gitignore).

## Đổi Page, đăng nhập lại, chạy lại bot (làm trên web)

Trang **Hàng chờ Reels / Cấu hình Bot** → khung *Cấu hình Bot* (chỉ Admin):

1. Nhập **Tên Page** và **Hồ sơ trình duyệt** (mỗi Page một hồ sơ, ví dụ `page2`) → **Lưu**. Bot tự áp dụng ở lần hỏi việc kế tiếp (~20 giây).
2. **Mở trình duyệt để đăng nhập / chuyển Page**: bot mở cửa sổ Facebook trên máy chạy bot; đăng nhập, chuyển sang Page, rồi **đóng cửa sổ**.
3. **Chạy lại bot**: nạp lại bot (cần mở bot bằng `npm start` hoặc `start-bot.bat`).

Muốn mở bot khi đang tắt thì phải bấm đúp `start-bot.bat` (web không tự mở được tiến trình trên máy).
Lệnh `npm run login` cũ vẫn dùng được để đăng nhập hồ sơ `default` bằng tay.

## Chạy

| Lệnh | Việc |
|---|---|
| `npm run dry` | Lấy 1 lô, gõ thử vào ô bình luận **không gửi**, chụp ảnh vào `shots/`, trả lại hàng chờ. Chạy được cả khi đang *Đăng tay*. |
| `npm run once` | Đăng thật 1 lô rồi dừng (cần chế độ *Bot tự đăng*). |
| `npm start` (hoặc `start-bot.bat`) | Chạy liên tục; nhịp và số lượng/ngày do máy chủ quyết định. Tự chạy lại khi bấm *Chạy lại bot* trên web. Ctrl+C để dừng. |

## Chuyển chế độ và tự dừng

- Trang **Hàng chờ Reels / Cấu hình Bot** → *Chế độ đăng*: **Đăng tay** ↔ **Bot tự đăng**, nhịp (giây, tối thiểu 10) và tối đa/ngày.
- Trạng thái **Kết nối** trên trang tự cập nhật: bot hỏi máy chủ ~15–20 giây/lần; quá 90 giây không thấy thì báo
  *mất kết nối* (kèm cảnh báo nổi cho admin nếu đang chọn Bot tự đăng).
- Bot tự chuyển về **Đăng tay** (bot vẫn mở, chỉ không đăng) khi:
  - Facebook hiện checkpoint, yêu cầu đăng nhập/xác minh, hoặc báo bị chặn;
  - đã bấm gửi nhưng không thấy comment hiện ra (lô đó nằm ở mục *Bot đang đăng / chưa chắc đã đăng* để admin kiểm tra:
    **Đã đăng** hoặc **Đưa lại hàng chờ**; bot không tự đăng lại để tránh trùng);
  - lỗi 3 lần liên tiếp (ví dụ ô bình luận không đứng tên Page).
- Bật lại *Bot tự đăng* sau khi đã kiểm tra trên Facebook.

## Tự mở lại bot (Windows Scheduled Task)

- Task **HoanTien Reel Bot** (tạo 18/11/2026) chạy `ensure-bot.vbs` → `ensure-bot.ps1` khi đăng nhập Windows và mỗi 5 phút.
- Nếu không còn tiến trình `node … supervisor.mjs / bot.mjs` thì mở `start-bot.bat` trong cửa sổ mới và ghi một dòng vào `ensure-bot.log`;
  bot đang chạy thì không làm gì (không sinh bot trùng).
- Chỉ chạy khi tài khoản Administrator đang đăng nhập (cửa sổ bot cần màn hình). Muốn tắt bot hẳn: tắt task trước
  (`schtasks /Change /TN "HoanTien Reel Bot" /DISABLE`), nếu không 5 phút sau bot sẽ được mở lại.
