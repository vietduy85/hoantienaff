# Module Thẻ tín dụng

Người dùng quản lý thẻ, nhập giao dịch (tay, file hoặc AI), xem hoàn tiền dự kiến theo kỳ sao kê, tối ưu bộ thẻ, tra cứu và so sánh thẻ. Admin quản lý mẫu chính sách, hồ sơ MCC và danh mục.

## Database riêng
- Connection `creditcard`, database `hoantien_creditcard`. Mọi model kế thừa `app/Models/CreditCard/CreditCardModel.php`.
- Migration ở `database/migrations/creditcard/`. Chạy bằng `credit-card:migrate`, nhưng **phải hỏi người dùng và backup trước** (`credit-card:backup --verify`).
- Không JOIN được với DB chính. Dữ liệu `users` phải lấy bằng truy vấn riêng rồi ghép trong PHP.

## File chính
| Phần | Vị trí |
|---|---|
| Route | `routes/web.php`: nhóm `prefix('thetindung')->name('credit-cards.')` (~dòng 190), API con `credit-cards.api.*`; admin `/admin/credit-card/*` (~dòng 738–1000) |
| Controller người dùng | `app/Http/Controllers/CreditCard/` (`CreditCardController`, `TransactionController`, `TransactionAiController`, `UserCardController`, `PolicyController`, `StatementController`, `CreditCardReportController`, `CashBook*`…) |
| Controller admin | `app/Http/Controllers/Admin/CreditCard/` (`SystemPolicyAdminController`, `CardProfileAdminController`, `PolicyMccAdminController`, `CreditCardUserAdminController`, `RcgvSyncController`…) |
| Service | `app/Services/CreditCard/` (84 file), thư mục con `Ai/`, `Import/`, `Optimizer/`, `Rcgv/` |
| View | `resources/views/credit-card/` (trang, `partials/`), `resources/views/components/credit-card/` (component, ví dụ `overview/transaction-form.blade.php`), `resources/views/admin/` (`credit-card-*`, `mcc-*`, `card-profiles`, `system-*`, `rcgv-sync`) |
| Command | `app/Console/Commands/CreditCard*.php` (`seed-templates`, `migrate`, `backup`, `mcc-map-build`, `rcgv-scan`, `fill-annual-fee`…) |

## Luồng chính
- **Nhập giao dịch:** `TransactionController` → `CreditCardTransactionService` → `MccCategoryResolver`, `MccEligibilityService`, `StatementPeriodService` → `CashbackRecordService` → `TierResolverService`, `PolicyEngineService`, `SpendQualificationService`, `CreditCard\CashbackCalculator`.
- **AI nhập ảnh/giọng nói:** `TransactionAiController` → `Ai/GeminiTransactionExtractor`. Phí AI tính qua `Ai/GeminiUsageRecorder` và `GeminiWeeklySettlement` rồi trừ vào **ví thật** (`WalletService`).
- **Chính sách:** `PolicyTemplate` → `Policy` → `PolicyVersion` → `PolicyTier` → `PolicyTierCategory`, kèm `CategoryCombo`.
- **Tối ưu bộ thẻ:** `CreditCardController` → `Optimizer/PortfolioOptimizerService` → `CardScenarioEvaluator`, `MonthlyAnnualFeeService`, `SpendingConditionAllocator`.
- **Báo cáo:** `CreditCardReportService`, xuất file qua `CreditCardReportExporter`.
- **Trang Sao kê** (`StatementController@index`, 3 tab `?tab=statements|limits|fees`):
  - tab Hạn mức và dư nợ: `CreditCardBalanceService` (chỉ đọc). Dư nợ hiện tại = kỳ đang chạy + kỳ vừa chốt chưa trả + kỳ cũ có sao kê "Chưa trả". Danh mục `hoan-tien`/`huy-giao-dich` bị trừ.
  - tab Phí: `CreditCardCumulativeSpendService`.
  - Test: `CreditCardBalanceTest`, `StatementPageTest`.
- **Làm mới Tổng quan sau khi lưu giao dịch** (`refreshOverview` trong `partials/overview-js`):
  - Chỉ gọi `credit-cards.api.overview`. API này trả `data` cùng `meta.summary` và `meta.card_metrics`, giống hệt `meta` của `api.cards.index`.
  - Trước 03/12/2026, trang gọi tuần tự 2 endpoint, mỗi endpoint đều chạy `forPage`.
  - Test: `OverviewRefreshSingleRequestTest`.
- **Trang Sao kê giao dịch của 1 thẻ** (`TransactionHistoryController`): khối mục tiêu/điều kiện lấy từ payload Tổng quan. Chọn kỳ đã qua ⇒ `forUser(..., asOf: đầu kỳ)` → `CreditCardOverviewService::forPage($userId, $asOf)` tính theo kỳ đó, với chính sách của kỳ (gán trong bộ nhớ, không ghi DB). Test: `TransactionHistoryPageTest`.

## Bẫy đã gặp
- **Hai lớp `CashbackCalculator`:** lớp của thẻ là `App\Services\CreditCard\CashbackCalculator`, **khác** lớp của affiliate.
- **Sửa lõi chính sách** (`TierResolverService` có 8 nơi phụ thuộc, `CashbackRecordService`, `CreditCard\CashbackCalculator`) ảnh hưởng nhiều luồng: nhập giao dịch, tính lại hàng loạt, tối ưu, gợi ý thẻ, báo cáo. Đây là logic tiền nên **phải hỏi trước**.
- **Module Thông báo** (`CardNotificationScanner`) dùng trực tiếp `StatementPeriodService`, `UserCard`, `Decimal`, `CreditCardCumulativeSpendService`. Sửa các lớp này thì chạy thêm `CardNotificationTest`.
- `StatementPeriodService::periodStartingAt()` **nhớ kết quả** (static) theo khóa (ngày mở kỳ, năm, tháng).
  - Lý do: đây là hàm thuần, trang 20 thẻ gọi hàng trăm lần.
  - Nếu sửa công thức kỳ thì giữ nguyên tắc: kết quả chỉ được phụ thuộc vào khóa đó. Nếu thêm đầu vào mới (ví dụ cột khác của thẻ), phải đưa nó vào khóa.
  - Test: `StatementPeriodMemoTest`.
- **Turbo Drive** (module Thẻ) chạy lại `<script>` nhúng ở mỗi lần chuyển trang:
  - Không gắn `document.addEventListener('alpine:init', …)` vô điều kiện. Sự kiện này chỉ phát ở lần tải đầu, nên listener bị dồn lại. Có `window.Alpine` thì gọi `Alpine.data()` luôn, không thì gắn với `{ once: true }`.
  - Danh sách lớn trong ô chọn (`searchable-select`, ô ngân hàng, ô mẫu chính sách ở Quản lý thẻ) chỉ được dựng khi ô **đang mở**. Dựng sẵn lúc đóng từng tốn khoảng 2.000 phần tử ẩn (trang So sánh).
- `cap_cat` của rule COMBO áp theo **từng danh mục**. Trần chung thì dùng `cap` ở bậc cộng với `counts_cap`.
- **Dữ liệu phí:**
  - chỉ lấy từ nguồn chính thức;
  - "miễn phí" không ghi 0;
  - chưa rõ thì để NULL.
- Mọi phí được lưu dưới dạng **phí năm**.
- Việc **rà soát** chính sách hoặc hồ sơ thì chỉ báo cáo, không tự sửa dữ liệu hay luật.
- Số tiền dùng `Decimal`, không dùng float.
- Hoạt động theo `updated_at` không đáng tin, vì hệ thống tính lại có thể chạm hàng loạt bản ghi (22/11).

## Test
- `tests/Feature/CreditCard/` (115 file), chạy đúng file liên quan. Ví dụ:
  - `CreditCardTransactionServiceTest`;
  - `CashbackPipelineTest`;
  - `CardPortfolioOptimizerTest`;
  - `Overview*Test`;
  - `CreditCardReport*Test`.
- `tests/Unit/CreditCard/CashbackCalculatorTest.php`.
- `tests/Feature/Admin/CreditCard*`, `Mcc*`, `RcgvSyncTest`.

## Tài liệu sâu hơn
- Thêm thẻ mới: `docs/CREDIT_CARD_ADD_CARD_PLAYBOOK.md`.
- Chính sách và hồ sơ MCC: `docs/CREDIT_CARD_POLICY_DEVELOPMENT_GUIDE.md`, `docs/CREDIT_CARD_MCC_WORKFLOW.md`.
- Tổng quan module: `docs/CREDIT_CARD_README.md`.
