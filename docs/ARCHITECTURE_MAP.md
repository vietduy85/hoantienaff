# Bản đồ kiến trúc HoanTien AFF (Graphify)

> Tạo ngày 25/11/2026 từ knowledge graph của Graphify 0.9.119 (`graphify-out/graph.json`: 8.424 node, 20.667 cạnh, đồ thị có hướng).
> Mọi quan hệ dưới đây lấy từ cạnh **EXTRACTED** (đọc trực tiếp từ code). Những luồng nào có thêm bước Graphify không thấy được đều ghi rõ nguồn xác minh (file:dòng).
> Tài liệu này là ảnh chụp tại một thời điểm. Khi cần chắc chắn, hãy truy vấn lại graph (mục 8) và đọc source.

---

## 1. Dự án có những module nào

Module được chia theo **quy tắc đường dẫn**, không phải theo cảm tính. Quy tắc nằm ở cuối tài liệu (Phụ lục A). Số node gồm class, method, closure và file.

| Module | Chịu trách nhiệm | Thành phần chính (vị trí) | Node |
|---|---|---|---|
| **Thẻ tín dụng** | Thẻ của người dùng, chính sách hoàn tiền (template → policy → version → tier → category rule), MCC, nhập giao dịch (tay / AI), kỳ sao kê, quota, tối ưu bộ thẻ, báo cáo | `app/Services/CreditCard/` (84 file), `app/Models/CreditCard/`, `app/Http/Controllers/CreditCard/`, `app/Http/Controllers/Admin/CreditCard/`, `database/migrations/creditcard/` | 4.031 |
| **Affiliate & nền tảng** | Tạo link affiliate (Shopee, ShopeeFood, TikTok, Lazada, AccessTrade, provider du lịch/nhà thuốc), ước tính hoàn tiền, đồng bộ đơn hàng và hoa hồng | `app/Services/{AddLiveTag,AccessTrade,Affiliate,Lazada,ShopeeFood,TikTok,RioHub,Url,Strategies,Providers,BulkLink}/`, `app/Services/CashbackCalculator.php`, `DashboardController`, `app/Console/Commands/Affiliate*` | 1.472 |
| **Ví & rút tiền** | Sổ cái ví (`wallet_transactions`), cộng/thu hồi tiền hoàn, rút tiền, chi trả, xuất file ngân hàng | `app/Services/WalletService.php`, `app/Models/{WalletTransaction,WithdrawRequest}.php`, `WalletController`, `Admin/PayoutController`, `app/Services/Payout/` | — (*) |
| **Social reels** | Hàng chờ bình luận Reels, bot đăng bình luận, gán đơn theo reel | `app/Services/Social/`, `SocialReel*`, `app/Jobs/PostReelQueueViaApi.php`, `tools/reel-bot/` (Node) | 341 |
| **Thông báo & push** | Chuông thông báo, Web Push, Zalo, thông báo admin | `app/Services/Notifications/`, `app/Services/Push/`, `app/Services/Zalo/`, `PushSubscription` | — (*) |
| **Agent API** | API cho trợ lý/agent bên ngoài (link, hoàn tiền, thẻ) xác thực bằng mã riêng | `routes/agent.php`, `app/Http/Controllers/Api/Agent/`, `app/Services/Agent/`, middleware `AuthenticateAgent` | — (*) |
| **Nội dung & so sánh giá** | Tin khuyến mãi, hướng dẫn, trang tĩnh, so sánh giá siêu thị (WinMart, BachHoaXanh…), cảnh báo Shopee thời trang | `app/Services/{PromotionNews,PriceComparison}/`, `GuideController`, `PriceComparisonController` | 349 |
| **Người dùng, auth & admin** | Tài khoản, đăng nhập (Breeze + Google), giới thiệu, thống kê truy cập, quản trị người dùng | `app/Models/User.php`, `app/Http/Controllers/Auth/`, `app/Http/Controllers/Admin/` | — (*) |
| **Lõi dùng chung** | Base controller, `Setting`, enum, rule, middleware, `app/Support` | `app/Support/`, `app/Providers/`, `app/Enums/`, `app/Http/Middleware/`, `app/Models/Setting.php` | — (*) |
| **Extension worker (Node)** | Chrome Extension MV3 và worker Playwright tạo link Shopee trên trình duyệt đã đăng nhập | `affiliate-worker/` | 218 |

(*) Các module này nhỏ. Node của chúng nằm rải trong cụm của module khác, nên không ghi số node riêng.

**Không có trong dự án** (đã kiểm tra thư mục): `app/Events`, `app/Listeners`, `app/Observers`, `app/Notifications`. Chỉ có **1 Job** (`PostReelQueueViaApi`, dispatch từ `ReelBotService.php:285`). Phản ứng theo sự kiện chạy qua **model event** đăng ký trong `AppServiceProvider` (ví dụ push thông báo khi `AffiliateOrderItem` hoặc `WalletTransaction` thay đổi, dòng 137–160).

### Hai database
- **DB chính** (`mysql`): người dùng, link, đơn affiliate, ví…
- **DB thẻ tín dụng** (connection `creditcard`, database `hoantien_creditcard`, `config/database.php:119`). Mọi model thẻ kế thừa `App\Models\CreditCard\CreditCardModel`, lớp này ghim `$connection = 'creditcard'` (dòng 32). Migration của DB thẻ nằm ở `database/migrations/creditcard/`.
- ⚠️ Không JOIN chéo hai database được. Code thẻ lấy dữ liệu ở DB chính bằng truy vấn riêng, rồi ghép trong PHP (xem `CreditCardUserAdminController`).

---

## 2. Sơ đồ quan hệ giữa các module

Số trên mũi tên là số cạnh **EXTRACTED** đi từ module này sang module kia (gồm calls, references, imports, inherits, implements). Chỉ vẽ cặp từ 10 cạnh trở lên. "Lõi dùng chung" và "Người dùng" được hầu hết module dùng nên chỉ vẽ mờ.

```mermaid
flowchart LR
  AFF[Affiliate & nền tảng]
  CC[Thẻ tín dụng]
  WAL[Ví & rút tiền]
  SOC[Social reels]
  NOTI[Thông báo & push]
  AGENT[Agent API]
  CONT[Nội dung & so sánh giá]
  USR[Người dùng / auth / admin]
  CORE[(Lõi dùng chung)]

  AFF -- 42 --> WAL
  AFF -- 14 --> CONT
  AFF -- 10 --> NOTI
  CONT -- 15 --> AFF
  SOC -- 30 --> AFF
  NOTI -- 22 --> CC
  WAL -- 10 --> AFF
  CC -- 7 --> WAL
  CC -- 8 --> AGENT
  AGENT -- 8 --> AFF
  USR -- 13 --> SOC
  USR -- 11 --> WAL

  AFF -. 125 .-> CORE
  CC -. 85 .-> CORE
  CC -. 86 .-> USR
  AFF -. 42 .-> USR
```

Đọc sơ đồ:
- **Affiliate → Ví (42)**: mọi service đồng bộ đơn đều gọi `WalletService` để cộng hoặc thu hồi tiền hoàn. Đây là điểm nối tài chính quan trọng nhất.
- **Thông báo → Thẻ tín dụng (22)**: `CardNotificationScanner` đọc trực tiếp nội bộ module thẻ (`StatementPeriodService`, `UserCard`, `Decimal`, `CreditCardCumulativeSpendService`…). Sửa các service thẻ này có thể làm hỏng thông báo nhắc thẻ.
- **Thẻ tín dụng → Ví (7)**: phí AI khi nhập giao dịch bằng ảnh/giọng nói bị trừ ví qua `GeminiUsageRecorder` và `GeminiWeeklySettlement` → `WalletService`. Đây là điểm duy nhất module thẻ chạm vào tiền thật của ví.
- **Thẻ tín dụng ↔ Affiliate**: gần như **độc lập**. Dưới 5 cạnh EXTRACTED; vài cạnh khác do suy đoán trùng tên method đều sai (mục 7).

---

## 3. Luồng nghiệp vụ quan trọng

### 3.1 Tạo link affiliate (người dùng dán link → link hoàn tiền)

```mermaid
flowchart TD
  R["POST /link-requests (routes/web.php)"] --> DC[DashboardController::store]
  DC -- "app(...) — Graphify KHÔNG thấy, xác minh tại DashboardController.php:134-136" --> DIR[DashboardCreateDirectLinkController]
  DC -.-> EXT[DashboardCreateExtensionLinkController]
  DC --> ALS[AffiliateLinkService] --> DLS[DirectLinkStrategy]
  DIR --> URL[UrlResolverService / PlatformResolver]
  DIR --> SHP[ShopeeLinkSetBuilder / ShopeeAffiliateUrl]
  DIR --> AT[AccessTradeLinkService]
  DIR --> LZ[LazadaLinkEstimateService]
  DIR --> TT[TikTokLinkEstimateService]
  DIR --> ACS[AffiliateCacheService] --> AC[(affiliate_cache)]
  DIR --> CALC["App\\Services\\CashbackCalculator (ước tính lúc tạo link)"]
  DIR --> PDS[ProductDataService]
  DIR --> LR[(LinkRequest)]
  DIR --> AAR[AffiliateAccountResolver]
```
- Nhánh **extension** (Shopee qua trình duyệt đã đăng nhập): `DashboardCreateExtensionLinkController` → `AffiliateCacheService`. Extension MV3 trong `affiliate-worker/` poll API `AffiliateJobController` qua HTTP. Liên kết Node ↔ PHP chỉ qua HTTP nên Graphify không nối được (mục 7).
- **Tạo link hàng loạt**: `Admin\BulkLinkController` → `BulkLinkConverter` → service riêng của từng sàn (`ShopeeLinkClient`/AddLiveTag, `ShopeeFoodAffiliateLinkService`, `TikTokAffiliateService`, `LazadaProductService`, `AccessTradeLinkService`).
- `App\Services\CashbackCalculator` có **5 nơi phụ thuộc** (đã đối chiếu grep, khớp 100%): `DashboardCreateDirectLinkController`, `DashboardCreateExtensionLinkController`, `AccessTradeCommissionEstimateService`, `ReelRefundEstimator`, `BenchmarkAffiliate`.

### 3.2 Đồng bộ đơn hàng và hoa hồng → ví

```mermaid
flowchart TD
  WT["Windows Task 'WindowScheduleSync' → php artisan affiliate:sync-all"] --> SA[AffiliateSyncAll]
  ADM["Admin › Đồng bộ đơn hàng (OrderSyncController)"] --> TK & LZS & SF
  SA --> SH[ShopeeApiSyncService] --> CI[ConversionsImporter]
  CI --> ALT["AddLiveTag API (ConversionsClient)"]
  SA --> TK[TikTokOrderSyncService] --> RH["RioHubClient (RioHub API)"]
  SA --> LZS[LazadaOrderSyncService] --> LZA[LazadaApiClient]
  LZS --> LZC[LazadaCashbackCalculator]
  SA --> SF[ShopeeFoodOrderSyncService] --> SFK["ShopeeFoodApiKeySource (AddLiveTag, source=food)"]
  SF --> SFC[ShopeeFoodCashbackCalculator]
  SA --> LF[LazadaFinalizeService]
  CI & TK & LZS & SF --> AOI[(AffiliateOrderItem)]
  CI & TK & LZS & SF & LF --> WS[WalletService]
  WS --> WTX[(WalletTransaction)]
  WS --> USR[(users.wallet_balance)]
```
- Đã xác minh mẫu với source: `ShopeeFoodOrderSyncService::applyWalletTransition` gọi `$wallet->creditCashback()` (dòng 639) và `reverseCashback()` (dòng 608).
- Tính hoàn tiền trên **đơn thật** do calculator riêng của từng sàn làm (`LazadaCashbackCalculator`, `ShopeeFoodCashbackCalculator`…), **khác** `App\Services\CashbackCalculator` (ước tính lúc tạo link). Graphify gắn cờ AMBIGUOUS vì tài liệu mô tả hai công thức khác nhau (mục 7).
- `WalletService` có **22 file phụ thuộc** thuộc 5 module: đồng bộ đơn, import Shopee CSV, rút tiền, chi trả, giới thiệu, phí AI thẻ, đăng ký, admin.

### 3.3 Ví, xu và rút tiền
`WalletController` → `WalletService` (`StoreWithdrawRequest`, `WithdrawAdminNotifier`) → `WithdrawRequest`, `WalletTransaction`. Admin chi trả: `Admin\PayoutController` → `WalletService`. Các exception nghiệp vụ: `DuplicateCashbackException`, `DuplicateWithdrawException`, `InsufficientBalanceException`, `InvalidWithdrawException`.

### 3.4 Thẻ tín dụng: nhập giao dịch → tính hoàn tiền

```mermaid
flowchart TD
  TC[CreditCard\\TransactionController] --> CTS[CreditCardTransactionService]
  AI["TransactionAiController (ảnh / giọng nói)"] --> GUR[GeminiUsageRecorder] --> WS["WalletService (DB chính)"]
  CTS --> MCR[MccCategoryResolver]
  CTS --> MES[MccEligibilityService]
  CTS --> SPS[StatementPeriodService]
  CTS --> CRS[CashbackRecordService]
  CRS --> TRS[TierResolverService]
  CRS --> PES[PolicyEngineService]
  CRS --> SQS[SpendQualificationService]
  CRS --> CCC["CreditCard\\CashbackCalculator"]
  CCC --> PTC[(PolicyTierCategory)]
  CCC --> TL[(TransactionLine)]
  TRS --> PV[(Policy / PolicyVersion / PolicyTier / CategoryComboItem)]
```
- `CashbackRecordService` còn được gọi từ: `PolicyService`, `PolicyChoiceService`, `TransactionImportService`, các command `CreditCardMccMappingRollout` và `CreditCardRecategorizeMccTransactions`. Sửa service này là sửa cả luồng tính lại hàng loạt.
- `TierResolverService` có **8 nơi phụ thuộc**: `CashbackRecordService`, `PortfolioOptimizerService`, `CardScenarioEvaluator`, `CashbackQuotaService`, `CreditCardOverviewService`, `CardRecommendationService`, `CardBenefitSearchService`, `PolicyEngineService`.

### 3.5 Thẻ tín dụng: tối ưu bộ thẻ và báo cáo
- **Tối ưu**: `CreditCardController` → `PortfolioOptimizerService` (22 phụ thuộc, 106 cạnh) → `CardScenarioEvaluator`, `TierResolverService`, `PolicyEngineService`, `StatementPeriodService`, `MonthlyAnnualFeeService`, `SpendingConditionAllocator`, `OnlinePaymentEligibilityResolver`, `CakeFreedomRule`, `Decimal`.
- **Báo cáo**: `CreditCardReportController`, `CreditCardController`, `SpendingProfileController` → `CreditCardReportService` → `StatementPeriodService`, `Transaction`, `UserCard`, `Category`. Xuất file qua `CreditCardReportExporter`.

---

## 4. Thành phần dùng chung (nhiều module phụ thuộc)

Đếm theo cạnh EXTRACTED: "module" là số module khác phụ thuộc vào thành phần này; "file" là số file phụ thuộc.

| Thành phần | Vị trí | Module | File | Ghi chú |
|---|---|---|---|---|
| `User` | `app/Models/User.php` | 10 | 79 | Model trung tâm của mọi module |
| `Controller` (base) | `app/Http/Controllers/Controller.php` | 9 | 99 | |
| `Setting` | `app/Models/Setting.php` | 8 | 33 | Cấu hình admin dạng key/value: đổi key là ảnh hưởng nhiều nơi |
| `AffiliateOrderItem` | `app/Models/AffiliateOrderItem.php` | 8 | 25 | Đơn affiliate: dùng ở ví, thông báo, admin, agent, reels |
| `WalletTransaction` | `app/Models/WalletTransaction.php` | 6 | 15 | **Tài chính** |
| `WalletService` | `app/Services/WalletService.php` | 5 | 22 | **Tài chính**: cửa ngõ duy nhất ghi sổ cái |
| `LinkRequest` | `app/Models/LinkRequest.php` | 3 | 23 | |
| `PushSubscription`, `WebPushSender` | `app/Models/`, `app/Services/Push/` | 3 | 6–7 | |
| `AffiliateAccount`, `AffiliateAccountResolver` | `app/Models/`, `app/Services/Affiliate/` | 2 | 16 / 10 | Chọn Affiliate ID theo người dùng |

Trong **nội bộ module thẻ**, các hub có nhiều file phụ thuộc nhất: `PolicyTemplate` (58), `Category` (57), `UserCard` (47), `CreditCardModel` (39), `PolicyTierCategory` (36), `Policy` (27), `PolicyTier` (26), `PolicyVersion` (24), `CategoryCombo` (21), `Transaction` (20), `Decimal` (17), `StatementPeriodService` (13).

---

## 5. Khu vực dễ gây ảnh hưởng dây chuyền khi sửa

1. **`WalletService` / `WalletTransaction` / `users.wallet_balance`**: 22 file, 5 module, liên quan tiền thật. Phải theo quy tắc tài chính trong `AGENTS.md` §3.1 (idempotency, transaction, test trùng lặp).
2. **`AffiliateOrderItem`**: đổi cột hoặc trạng thái ảnh hưởng 4 service đồng bộ, ví, thông báo (model event trong `AppServiceProvider`), admin, agent API, reels.
3. **Lõi chính sách thẻ** (`PolicyTemplate` → `Policy` → `PolicyVersion` → `PolicyTier` → `PolicyTierCategory`, `TierResolverService`, `CashbackRecordService`, `CreditCard\CashbackCalculator`): ảnh hưởng nhập giao dịch, tính lại hàng loạt, tối ưu, gợi ý thẻ, báo cáo, thông báo nhắc thẻ.
4. **`StatementPeriodService` / `UserCard` / `Decimal`**: module Thông báo (`CardNotificationScanner`) dùng trực tiếp.
5. **`Setting`**: key cấu hình đọc ở 8 module.
6. **`User`**: 79 file. Đổi quan hệ, cast hay accessor đều cần kiểm tra rộng.
7. **Ba lớp tên `CashbackCalculator`** (`App\Services\…` cho link; `App\Services\CreditCard\…` cho thẻ; `App\Services\Lazada\LazadaCashbackCalculator`, `ShopeeFoodCashbackCalculator` cho đơn): rất dễ sửa nhầm lớp. Khi truy vấn Graphify, dùng dạng `đường/dẫn.php::CashbackCalculator`.

---

## 6. Lịch chạy và tác vụ nền

- **Windows Task Scheduler**, cấu hình ngoài repo, đã thấy trên máy chủ ngày 24/11/2026:
  - `WindowScheduleSync` chạy `artisan affiliate:sync-all`;
  - `HoanTien-Shopee-Missing-Check` chạy `affiliate:sync-all --shopee-only --if-shopee-missing`;
  - `HoanTien-UsageEvents-Prune` chạy `model:prune UsageEvent`;
  - `HoanTienAff-Database-Backup` chạy `scripts/database-backup/backup-database.ps1`;
  - `HoanTien Reel Bot` chạy `tools/reel-bot/ensure-bot.vbs`;
  - `Daukhi-8090` chạy `php -S 127.0.0.1:8090`;
  - `Cloudflare Tunnel`.
- **`routes/console.php`** có 5 lịch Laravel: `affiliate:cache-cleanup` (03:00), `logs:prune --days=7` (03:30), `model:prune UsageEvent` (03:40), `zalo-oa:token` (04:00), `gemini:settle-weekly` (thứ Hai 04:30).
  - ⚠️ **Cần kiểm tra thủ công:** không thấy Windows task nào chạy `php artisan schedule:run`. Nếu đúng vậy thì 5 lịch này không tự chạy; riêng `model:prune UsageEvent` có task riêng.
- **Queue**: chỉ một Job `PostReelQueueViaApi` chạy trên queue `LinkEnrichment::QUEUE`. Việc làm giàu dữ liệu link dùng `afterResponse` (xem `docs/queue-system.md`).

---

## 7. Giới hạn của bản đồ, cần kiểm tra thủ công

| Giới hạn | Ví dụ thực tế | Cách xử lý |
|---|---|---|
| **Cạnh `calls` INFERRED đoán theo tên method**: 481/1.500 cạnh liên module là INFERRED, phần lớn là nhiễu | `PortfolioOptimizerService → ReelOrderAttributionAlert` (do `->count()`), `ShopeeLinkClient → PolicyChoiceService` (do `->config()`) | Chỉ tin cạnh **EXTRACTED**. Cạnh INFERRED phải đối chiếu source |
| **`app(X::class)` / container binding cùng namespace không qua `use`** | `DashboardController` → `DashboardCreateDirectLinkController` (dòng 134); `AppServiceProvider` → `UserPushDispatcher` | Khi `affected` trả về ít hơn dự kiến, grep thêm `X::class` |
| **Route → Controller**: chỉ nối được controller có lệnh `use` trong file route | `routes/web.php` có 63 `use` và 23 tham chiếu FQCN trực tiếp | Tra `php artisan route:list` hoặc grep `routes/` |
| **Eloquent relationship, magic method, facade, `$model->relation`** | Quan hệ `hasMany`/`belongsTo` chỉ thấy ở dạng reference tới lớp model, không có tên quan hệ | Đọc model |
| **Blade, Alpine, Tailwind** | 215 file Blade chỉ có node cho phần PHP nhúng. Biến truyền vào view, `x-data`, `$store` không thành quan hệ | Grep view theo tên route/biến |
| **Migration** (class ẩn danh) và **config** (mảng): 190 file không có symbol | Bảng/cột/khoá ngoại không thành node riêng | Xem `database/migrations` và schema thật |
| **Liên kết qua HTTP/JS ↔ PHP** | Extension MV3, `affiliate-worker`, `reel-bot` gọi API Laravel | Xem `docs/worker-extension.md`, `tools/reel-bot/README.md` |
| **File JS lỗi cú pháp với parser** | `affiliate-worker/playwright/cdp/CustomLinkWorker.js`: không trích được symbol | Đọc trực tiếp |
| **Mâu thuẫn trong tài liệu** (AMBIGUOUS) | Ngưỡng `>=0.52` (lúc tạo link) và `>0.52` (đơn thật); extension poll bằng `chrome.alarms` hay `setTimeout` | Đối chiếu code trước khi dựa vào tài liệu |
| **Tests không nằm trong graph** | `tests/` bị loại để giữ bản đồ gọn | Tìm test bằng grep tên lớp |

Những thứ đã cố ý loại khỏi graph (`.graphifyignore`):
- `.env*`, `vendor`, `node_modules`, `storage`, `bootstrap/cache`, `public/*` (trừ `sw.js`);
- file dump `.sql`, `.zip`, `.log`, `.db`, `database/data/`, `backup/`, `_rollback/`, script PHP tạm ở thư mục gốc;
- hồ sơ trình duyệt của reel-bot (chứa cookie đăng nhập);
- tài liệu sự cố/audit/hiệu năng và các file docs có token thật (`api-endpoints.md`, `deployment.md`, `BUG_AUDIT_*`…).

---

## 8. Cách dùng Graphify trong dự án

```powershell
# Lệnh: C:\Users\Administrator\.local\bin\graphify.exe  (đã có trong PATH sau khi mở shell mới)
graphify explain "PortfolioOptimizerService"                       # 1 thành phần + toàn bộ quan hệ
graphify path "OrderSyncController" "WalletTransaction"             # đường đi ngắn nhất A → B
graphify affected "app/Services/WalletService.php::WalletService"  # ai bị ảnh hưởng nếu sửa X
graphify query "luồng tính hoàn tiền giao dịch thẻ" --budget 1500  # tìm theo câu hỏi (BFS)
graphify god-nodes --top 20                                          # các hub kiến trúc
graphify update .                                                    # cập nhật sau khi sửa code (AST, không tốn token)
```
- Tên trùng giữa code và docs (ví dụ `WalletService`) → dùng `đường/dẫn.php::Tên`.
- **Xem sơ đồ** (mở bằng trình duyệt, file cục bộ):
  - `graphify-out/graph.html`: bản đồ tương tác theo cụm (618 cụm).
  - `graphify-out/hoantienaff-callflow.html`: sơ đồ kiến trúc / call-flow dạng Mermaid.
  - `graphify-out/GRAPH_TREE.html`: cây thư mục → class → quan hệ.
  - `graphify-out/GRAPH_REPORT.md`: báo cáo god node, cụm, cạnh AMBIGUOUS.
- **Cập nhật bản đồ**:
  - sửa code: chạy `graphify update .`;
  - sửa tài liệu trong `docs/`: chạy `/graphify . --update` trong Claude Code (có đọc lại tài liệu, tốn token);
  - dựng lại toàn bộ: `/graphify . --force`.

---

## Phụ lục A: Quy tắc gán module (theo đường dẫn file, xét theo thứ tự)

1. `docs/`, `README` → Tài liệu
2. chứa `CreditCard|creditcard|credit-card|Optimizer` → Thẻ tín dụng
3. `Social|Reel|reel-bot|PostReelQueue` → Social reels
4. `/Agent/`, `routes/agent.php`, `AuthenticateAgent` → Agent API
5. `Wallet|Withdraw|Payout|Finance|BankExport|Duplicate*Exception|InsufficientBalance` → Ví & rút tiền
6. `Notification|Push|Zalo|WelcomeNotice|Announcement` → Thông báo & push
7. `affiliate-worker/` → Extension worker
8. `PromotionNews|Guide|StaticPage|PriceComparison|FashionAlert` → Nội dung & so sánh giá
9. `Affiliate|AddLiveTag|AccessTrade|TikTok|Lazada|ShopeeFood|Shopee|RioHub|/Url/|UrlResolver|Strategies|/Providers/|ProviderFactory|BulkLink|ProductData|CashbackCalculator|LinkRequest|Dashboard|OrderController|OrderSync|Click|Campaign` → Affiliate & nền tảng
10. `User|Auth|Referral|Profile|UsageStat|UsageEvent|DataDeletion|Role|Permission|/Admin/` → Người dùng, auth & admin
11. `database/` → Migration DB chính; `resources/` → Frontend; `routes/` → Routes
12. `app/{Support,Providers,Exceptions,Enums,Contracts,View,Rules,Http/Middleware}`, `Models/Setting`, `config/`, `bootstrap/` → Lõi dùng chung
