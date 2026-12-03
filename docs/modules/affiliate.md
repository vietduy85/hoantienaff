# Module Affiliate & nền tảng

Người dùng dán link sản phẩm, hệ thống trả về link affiliate kèm ước tính hoàn tiền. Đơn hàng được đồng bộ từ API của các sàn, rồi tiền hoàn được cộng vào ví.

## File chính
| Phần | Vị trí |
|---|---|
| Tạo link (web) | `app/Http/Controllers/DashboardController.php` (`store`) → `DashboardCreateDirectLinkController.php`, `DashboardCreateExtensionLinkController.php` (gọi qua `app()` ở dòng ~134) |
| Nhận diện sàn | `app/Services/UrlResolverService.php`, `app/Services/Url/` (`PlatformResolver`, `CodeDetectRules`, `AffiliateDetectRuleRepository`) |
| Shopee | `app/Services/AddLiveTag/` (`ShopeeLinkClient`, `ConversionsImporter`, `ShopeeApiSyncService`), `app/Services/Affiliate/ShopeeLinkSetBuilder.php` |
| ShopeeFood / TikTok / Lazada / AccessTrade | `app/Services/ShopeeFood/`, `TikTok/`, `Lazada/`, `AccessTrade/`; TikTok gọi qua `app/Services/RioHub/` |
| Ước tính hoàn tiền lúc tạo link | `app/Services/CashbackCalculator.php` |
| Tạo link hàng loạt (admin) | `Admin/BulkLinkController.php` → `app/Services/BulkLink/`, view `admin/bulk-link/index.blade.php` |
| Đồng bộ đơn | `app/Console/Commands/AffiliateSyncAll.php` (`affiliate:sync-all`), admin `Admin/OrderSyncController.php` |
| Đơn của người dùng | `OrderController.php`, view `orders/` |
| Cấu hình | `Admin/AffiliateConfigController`, `AffiliateAccountController`, `AffiliateDetectRuleController`, `AccessTradeConfigController`, model `Setting` |
| Extension (Node) | `affiliate-worker/`; poll API `/api/extension/*` (`routes/web.php` ~dòng 397) |

## Luồng
1. **Tạo link:** `DashboardController::store` → `DashboardCreateDirectLinkController` → `UrlResolverService`/`PlatformResolver` → service của sàn → `AffiliateCacheService` → `CashbackCalculator` (ước tính) → lưu `LinkRequest`.
2. **Đồng bộ đơn:** `affiliate:sync-all` → `ShopeeApiSyncService`/`ConversionsImporter`, `TikTokOrderSyncService`, `LazadaOrderSyncService`, `ShopeeFoodOrderSyncService` → ghi `AffiliateOrderItem` → `WalletService::creditCashback()` hoặc `reverseCashback()`.

## Bẫy đã gặp
- Có **nhiều lớp tính hoàn tiền**:
  - `App\Services\CashbackCalculator`: chỉ ước tính lúc tạo link.
  - Đơn thật dùng calculator riêng của từng sàn: `LazadaCashbackCalculator`, `ShopeeFoodCashbackCalculator`, `TikTokCashbackCalculator`.
  - Đừng sửa nhầm lớp. Không sửa các lớp này khi chưa được duyệt (logic tiền).
- Graphify **không thấy** lời gọi `app(DashboardCreateDirectLinkController::class)`. Khi tra nơi phụ thuộc, grep thêm `::class`.
- API AddLiveTag giới hạn **30 link/phút**. Khi bị chặn, breaker lưu ở cache key `addlivetag_shopee_link_rate_limited_until`, và tạo link hàng loạt tự chia đợt.
- Quy tắc nhận diện sàn do admin quản lý trong DB, có thứ tự ưu tiên. Phải giữ nguyên thứ tự này.
- Không sửa extension khi chưa được yêu cầu.
- Đồng bộ chạy bằng Windows Task (`WindowScheduleSync`, `HoanTien-Shopee-Missing-Check`), không qua `schedule:run`. Không đổi lịch.
- Trang Admin Đồng bộ đơn (`OrderSyncController@index`):
  - Số đơn theo ngày và tháng, và tổng / hoàn thành / đã hủy, được gộp thành 1 câu mỗi loại (`orderWindowCounts`, `platformStatusCounts`). Trước đây là 32 câu.
  - Sàn được so bằng `platform = ?` trong `CASE`, không dùng `GROUP BY`, để giữ đúng collation như cách cũ.
  - Không gọi `Schema::hasColumn` trong vòng lặp: mỗi lần gọi là một câu `information_schema` (khoảng 5 ms). Dùng `hasColumn()` có nhớ kết quả.
  - Test đối chiếu: `OrderSyncCountsTest`.

## Test
- `tests/Feature/` gồm `AffiliateSyncAll*`, `TikTok*`, `Lazada*`, `ShopeeFood*`, `Shopee*`, `DashboardDirectLink*`, `AffiliateLinkStrategyTest`, `PlatformResolverIntegrationTest`, `OrderPagesTest`, và các thư mục `AccessTrade/`, `Services/Lazada`, `Services/ShopeeFood`.
- `tests/Feature/Admin/` gồm `BulkLinkTest`, `OrderSync*`, `Affiliate*`.
- `tests/Unit/Services/` (calculator, resolver, BulkLink…).

## Tài liệu sâu hơn
`docs/dashboard-flow.md`, `docs/affiliate-cache.md`, `docs/worker-extension.md`, `docs/queue-system.md`, `docs/tiktok-autosync-windows-task.md`.
