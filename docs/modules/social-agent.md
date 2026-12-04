# Module Social reels & Agent API

## Social reels
Bot bình luận dưới Reels Facebook kèm link hoàn tiền, có hàng chờ bình luận và gán đơn theo reel.

| Phần | Vị trí |
|---|---|
| Service | `app/Services/Social/` (`ReelBotService`, `ReelCommentService`, `ReelAccounts`, `ReelOrderAttributionAlert`, `ReelRefundEstimator`, `MetaGraphClient`…) |
| Job duy nhất của dự án | `app/Jobs/PostReelQueueViaApi.php`, dispatch từ `ReelBotService.php:285` |
| API cho bot | `app/Http/Controllers/Api/ReelBotController.php`, route `api/reel-bot/*` trong `routes/agent.php` |
| Admin / người dùng | `Admin/SocialReelController.php`, `SocialReelCommentController.php`, view `admin/social-reels/` |
| Bot (Node) | `tools/reel-bot/`. Thư mục `profile*/` chứa cookie đăng nhập, **không đọc và không đưa vào đâu** |

**Bẫy:**
- Bot gọi `POST /api/reel-bot/next` khoảng 2 giây/lần. Người dùng chủ ý giữ nhịp này, đừng đề xuất giãn.
- Bot được chạy bởi Windows Task `HoanTien Reel Bot`.
- Bot Reels **khác** extension tạo link (`/api/extension/*`).
- `ReelRefundEstimator` dùng `App\Services\CashbackCalculator` (lớp ước tính của affiliate).
- **Quota mỗi Reels** (`social.reels.pick_max_per_reel`) tính dồn mọi thời điểm, không theo ngày. Mọi Reels phù hợp đều đủ quota thì `ReelQuotaRescue` (26/11/2026):
  - Nâng tạm +2. Phần nâng lưu riêng ở `social.reels.quota_bonus`, không sửa quota admin đặt.
  - Trong lúc này chọn Reels ngẫu nhiên và báo Admin qua chuông (kind `reel_quota_rescue`), kèm push.
  - Bỏ phần nâng khi có Reels mới (`created_at` sau lần nâng, usable) hoặc khi admin lưu cách chọn.
  - Dùng `quotaMax()` (đang áp dụng), không dùng `pickMax()` (admin đặt), khi lọc Reels.
- **Thống kê đầu trang Kho Reels** (`SocialReelController::reelStats`): Reels còn quota, tổng comment còn trống, comment hôm nay/tuần/tháng so **cùng kỳ** kỳ trước. Đếm giống quota (bỏ comment thử, comment lỗi), chỉ kho của Affiliate ID đang chạy. Dữ liệu comment có từ 10/11/2026.

**Test:** `tests/Feature/Reel*Test.php`, `SocialReel*Test.php`, `tests/Feature/Admin/SocialReelAdminTest.php`.

## Agent API
API để trợ lý/agent bên ngoài tạo link, xem hoàn tiền và thẻ. Xác thực bằng mã client riêng.

| Phần | Vị trí |
|---|---|
| Route | `routes/agent.php` |
| Controller | `app/Http/Controllers/Api/Agent/` |
| Service | `app/Services/Agent/` (`AgentAccountLinkService`, `AgentAudit`, `AgentCashbackReadService`) |
| Middleware | `AuthenticateAgent` |
| Tạo client | command `AgentClientCreate` |

**Bẫy:**
- Agent đọc `AffiliateOrderItem` và dữ liệu thẻ, nên đổi cột ở hai nơi này có thể làm hỏng API.
- Không ghi token hay mã client vào log hoặc tài liệu.

**Test:** `tests/Feature/Agent/AgentApiTest.php`, `AgentLinkCreateTest.php`.

## Nội dung & so sánh giá (nhỏ, ghi kèm)
- Tin khuyến mãi và hướng dẫn: `app/Services/PromotionNews/`, `GuideController`, `StaticPageController`.
- So sánh giá: `app/Services/PriceComparison/`, `PriceComparisonController`.
- Cảnh báo thời trang Shopee: `ShopeeFashionAlertService`.
- Test: `tests/Feature/PromotionNews/`, `PriceComparison/`, `GuideCenterTest.php`, `ShopeeFashionAlertTest.php`.
