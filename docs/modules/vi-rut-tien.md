# Module Ví & rút tiền

⚠️ **Đây là logic tiền thật.** Mọi thay đổi về số dư, sổ cái, cộng/thu hồi, rút tiền hay trạng thái đều phải theo `AGENTS.md` §3.1 và **hỏi người dùng trước**.

## File chính
| Phần | Vị trí |
|---|---|
| Sổ cái (cửa ngõ duy nhất ghi tiền) | `app/Services/WalletService.php` |
| Model | `app/Models/WalletTransaction.php` (bảng `wallet_transactions`), `WithdrawRequest.php`, cột `users.wallet_balance` |
| Người dùng | `WalletController.php` (`/wallet`, `/wallet/withdraw`), view `resources/views/wallet/index.blade.php` |
| Admin | `Admin/WithdrawRequestController.php`, `Admin/PayoutController.php`, `Admin/FinanceController.php`; `app/Services/{FinanceService,BankExportService}.php`, `app/Services/BankExports/`, `app/Services/Payout/` (`VietQrPayload`, `WithdrawAdminNotifier`) |
| Exception nghiệp vụ | `DuplicateCashbackException`, `DuplicateWithdrawException`, `InsufficientBalanceException`, `InvalidWithdrawException` |
| Command | `WalletBootstrapLedger`, `MigratePendingWithdrawTransactions` |

## Ai ghi vào ví (22 file phụ thuộc `WalletService`)
- **Đồng bộ đơn:** các service đồng bộ Shopee, TikTok, Lazada, ShopeeFood và `LazadaFinalizeService` gọi `creditCashback` / `reverseCashback`.
- **Import Shopee CSV:** `AffiliateImportShopee`.
- **Thưởng giới thiệu và thưởng chào mừng:** `ReferralService`, luồng đăng ký.
- **Phí AI của module thẻ:** `GeminiUsageRecorder`, `GeminiWeeklySettlement`, lệnh `gemini:settle-weekly`.
- **Rút tiền và chi trả:** `WalletController`, `PayoutController`.

## Bẫy đã gặp
- **Ràng buộc chống ghi trùng:** `wallet_transactions` có unique (`reference_type`, `reference_id`, `type`), nên ghi trùng sẽ bị chặn. Khi viết test, mỗi giao dịch phải dùng `reference_id` khác nhau.
- **Không tính lại số dư** từ lịch sử hoàn tiền, trừ khi thiết kế sổ cái yêu cầu.
- **Model event:** `AppServiceProvider` (dòng ~137–160) đăng ký sự kiện khi `WalletTransaction` hoặc `AffiliateOrderItem` thay đổi để bắn push thông báo. Sửa model thì xem cả phần này.
- **Định nghĩa "người đã mua đơn"** (thống kê admin): có `wallet_transactions` thoả cả bốn điều kiện:
  - type `cashback`;
  - direction `credit`;
  - status `completed`;
  - `reference_type` = `affiliate_order_item`.
- **Thưởng giới thiệu (từ 02/12/2026)**:
  - Luật: `ReferralService`. Với 5 đơn hoàn thành đầu tiên, bạn mới được nâng lên 75% hoa hồng sau thuế, người giới thiệu nhận 25%.
  - Ghi ví: `WalletService::creditReferralBonus` / `reverseReferralBonus`, type `referral` (thu hồi là `refund`), `reference_type` `referral_new_user_bonus` / `referral_referrer_bonus`, `reference_id` = id dòng đơn.
  - Được gọi từ `creditCashback` / `reverseCashback` qua try/catch, nên lỗi phần thưởng không chặn tiền hoàn gốc.
  - Lượt đã thưởng 20.000đ theo luật cũ (`reference_type='referral'`) giữ nguyên.
  - Test: `tests/Feature/ReferralTest.php`.
- **Chi trả Mức B** chưa làm.
- **Push báo rút tiền** (`WithdrawAdminNotifier` → `WebPushSender`):
  - Apple/Google trả 410 thì dòng `push_subscriptions` bị xoá, nhưng máy vẫn giữ đăng ký cũ.
  - Vì vậy trang `/admin/rut-tien` gọi `admin.push.check` để báo "bật lại". Nút Bật gỡ đăng ký cũ rồi đăng ký mới.
  - Lỗi phía máy được ghi vào log `Web push: bật thông báo thất bại trên máy` (gồm bước và tên lỗi).
  - Log `Web push: thiết bị đã nhận` cho biết máy nào thật sự hiện thông báo.

## Test
- `tests/Feature/WalletServiceTest.php`, `WalletServiceReversalGuardTest.php`, `WalletControllerTest.php`, `WalletBootstrapLedgerTest.php`.
- `WithdrawRequestTest.php`, `WelcomeBonusTest.php`, `GeminiWeeklySettlementTest.php`.
- `tests/Feature/Admin/PayoutMobileTest.php`, `WithdrawRequest*Test.php`, `UserPendingCashbackTest.php`.
- `tests/Feature/CreditCard/AiWalletChargeTest.php`.
