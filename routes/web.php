<?php

use App\Http\Controllers\Admin\AccessTradeConfigController;
use App\Http\Controllers\Admin\AffiliateAccountController;
use App\Http\Controllers\Admin\AffiliateConfigController;
use App\Http\Controllers\Admin\AffiliateDetectRuleController;
use App\Http\Controllers\Admin\AffiliateShortLinkController;
use App\Http\Controllers\Admin\CreditCard\MccCodeAdminController;
use App\Http\Controllers\Admin\CreditCard\MccMerchantAdminController;
use App\Http\Controllers\Admin\CreditCard\RcgvSyncController;
use App\Http\Controllers\Admin\CreditCard\PolicyMccAdminController;
use App\Http\Controllers\Admin\CreditCard\PolicyMccCategoryMapAdminController;
use App\Http\Controllers\Admin\CreditCard\SpendQualificationAdminController;
use App\Http\Controllers\Admin\CreditCard\SpendQualificationTemplateApiController;
use App\Http\Controllers\Admin\CreditCard\SystemCategoryAdminController;
use App\Http\Controllers\Admin\CreditCard\SystemComboAdminController;
use App\Http\Controllers\Admin\CreditCard\SystemPolicyAdminController;
use App\Http\Controllers\Admin\CreditCard\SystemPolicyApiController;
use App\Http\Controllers\Admin\FinanceController;
use App\Http\Controllers\Admin\OrderSyncController;
use App\Http\Controllers\Admin\ShopeeFashionAlertConfigController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WithdrawRequestController;
use App\Http\Controllers\Api\AffiliateJobController;
use App\Http\Controllers\Api\LinkRequestController;
use App\Http\Controllers\Api\PriceComparisonController;
use App\Http\Controllers\Auth\CheckUsernameController;
use App\Http\Controllers\Auth\CompleteProfileController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\CreditCard\AnnualFeeController;
use App\Http\Controllers\CreditCard\CategoryComboController;
use App\Http\Controllers\CreditCard\CashBookAiController;
use App\Http\Controllers\CreditCard\CashBookController;
use App\Http\Controllers\CreditCard\CategoryKeywordController;
use App\Http\Controllers\CreditCard\CategoryController;
use App\Http\Controllers\CreditCard\CategoryRuleController;
use App\Http\Controllers\CreditCard\CreditCardController;
use App\Http\Controllers\CreditCard\CreditCardLookupController;
use App\Http\Controllers\CreditCard\CreditCardReportController;
use App\Http\Controllers\CreditCard\SpendingProfileController;
use App\Http\Controllers\CreditCard\CreditCardSettingController;
use App\Http\Controllers\CreditCard\PolicyController;
use App\Http\Controllers\CreditCard\PolicyTemplateController;
use App\Http\Controllers\CreditCard\StatementController;
use App\Http\Controllers\CreditCard\TierController;
use App\Http\Controllers\Admin\GeminiPricingController;
use App\Http\Controllers\CreditCard\TransactionAiController;
use App\Http\Controllers\CreditCard\TransactionController;
use App\Http\Controllers\CreditCard\TransactionHistoryController;
use App\Http\Controllers\CreditCard\UserCardController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Debug\CookieDebugController;
use App\Http\Controllers\Debug\PlaywrightController;
use App\Http\Controllers\Debug\ProviderController;
use App\Http\Controllers\Debug\ShopeeLoginController;
use App\Http\Controllers\Debug\T2TestRotateSessionController;
use App\Http\Controllers\Debug\WorkerController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PromotionNewsController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\ShopeeFashionAlertController;
use App\Http\Controllers\StaticPageController;
use App\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (Auth::check()) {
        return redirect()->route('dashboard');
    }

    return view('auth.login');
});

Route::get('/auth/google', [GoogleController::class, 'redirect'])->name('google.redirect');
Route::get('/auth/google/callback', [GoogleController::class, 'callback'])->name('google.callback');

Route::get('/debug/provider', [ProviderController::class, 'index']);
Route::post('/debug/provider', [ProviderController::class, 'test']);

Route::get('/debug/worker', [WorkerController::class, 'index']);
Route::get('/debug/playwright', [PlaywrightController::class, 'index']);

Route::get('/debug/shopee-login', [ShopeeLoginController::class, 'index']);
Route::post('/debug/shopee-login/check', [ShopeeLoginController::class, 'login']);
Route::post('/debug/shopee-login/interactive', [ShopeeLoginController::class, 'loginInteractive']);
Route::post('/debug/shopee-login/session-test', [ShopeeLoginController::class, 'sessionTest']);
Route::post('/debug/shopee-login/dashboard-test', [ShopeeLoginController::class, 'dashboardTest']);
Route::post('/debug/shopee-login/profile-test', [ShopeeLoginController::class, 'profileTest']);

Route::get('/debug/cookies', [CookieDebugController::class, 'index']);
Route::get('/debug/set-cookie', [CookieDebugController::class, 'setCookie']);

Route::get('/check-username', CheckUsernameController::class);

// Thống kê truy cập: trình duyệt gửi lô sự kiện (gom ~10 giây / khi rời trang) — xem resources/js/usage-tracker.js.
// Đến từ tên miền cũ hoantien.xyz: đánh dấu để hiện thông báo đổi tên miền một lần.
Route::get('/chuyen-ten-mien', App\Http\Controllers\DomainMovedController::class)->name('domain-moved');

Route::post('/usage-events',[App\Http\Controllers\UsageEventController::class, 'store'])
    ->middleware(['auth', 'throttle:60,1'])
    ->name('usage-events.store');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard')->middleware('forensic');
    Route::post('/link-requests', [DashboardController::class, 'store'])->name('link-requests.store')
        ->middleware(['forensic', \App\Http\Middleware\RejectStalePage::class]);
    Route::post('/link-requests/{linkRequest}/toggle-pin', [DashboardController::class, 'togglePin'])->name('link-requests.toggle-pin');
    // Comment link hoàn tiền lên Reels của Page/IG HoanTien (tắt mặc định: services.meta.reels_enabled).
    Route::get('/link-requests/{linkRequest}/reel-preview', [App\Http\Controllers\SocialReelCommentController::class, 'preview'])
        ->whereNumber('linkRequest')
        ->middleware('throttle:60,1')
        ->name('link-requests.reel-preview');
    Route::post('/link-requests/{linkRequest}/reel-comment', [App\Http\Controllers\SocialReelCommentController::class, 'store'])
        ->whereNumber('linkRequest')
        ->middleware('throttle:10,1')
        ->name('link-requests.reel-comment');

    // Nút "Liên kết Zalo" trên trang chủ (Agent API, mặc định tắt theo config/agent.php).
    Route::post('/zalo-link-code', [\App\Http\Controllers\ZaloLinkCodeController::class, 'store'])
        ->middleware('throttle:5,1')->name('zalo-link-code.store');

    // Thông báo "cào xu" đơn Shopee thời trang (hoa hồng 7%) trên trang chủ.
    Route::post('/shopee-fashion-alert/acknowledge', [ShopeeFashionAlertController::class, 'acknowledge'])
        ->name('shopee-fashion-alert.acknowledge');
    Route::post('/shopee-fashion-alert/disable', [ShopeeFashionAlertController::class, 'disable'])
        ->name('shopee-fashion-alert.disable');

    // T2 v2: trả về CSRF token HIỆN TẠI của session để frontend self-recover
    // khi POST bị 419 (session/rotation tạo token mới). GET nên không bị CSRF
    // middleware chặn. Không regenerate session/token, không logout, không cache.
    Route::get('/csrf-token', function () {
        // Trang chủ (mọi phiên bản) gọi khi mở / quay lại tab: ghi nhận user đang mở trang cũ để Admin nhắc.
        if (request()->ajax()) {
            app(\App\Support\StalePages::class)->observe(request(), \App\Support\StalePages::SOURCE_OPEN);
        }

        return response()->json([
            'token' => request()->session()->token(),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    })->name('csrf-token');

    // Mã phiên bản trang hiện tại (giao diện + bản build), để tab mở lâu biết mình đã cũ và tự tải lại.
    Route::get('/ui-build', function (\App\Services\UiVersionService $ui) {
        app(\App\Support\StalePages::class)->observe(request(), \App\Support\StalePages::SOURCE_OPEN);

        return response()->json(['build' => $ui->buildFor(request()->user())])
            ->header('Cache-Control', 'no-store, private');
    })->name('ui-build');

    // TEMPORARY controlled-test tool for the T2 V2 CSRF self-recovery proof
    // (Phase 1 approved). POST-only; auth; flag-gated; user_id=5 only;
    // rotates current session id + CSRF token, returns fingerprints only.
    // Remove in Phase 8.
    Route::post('/__t2-test/rotate-session', T2TestRotateSessionController::class)
        ->name('t2-test.rotate-session');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])
        ->middleware('throttle:10,1')->name('profile.destroy');
    Route::post('/profile/huy-yeu-cau-xoa', [ProfileController::class, 'cancelDeletion'])->name('profile.deletion.cancel');

    Route::get('/complete-profile', [CompleteProfileController::class, 'create'])->name('complete-profile.create');
    Route::post('/complete-profile', [CompleteProfileController::class, 'store'])->name('complete-profile.store');

    Route::get('/referrals', [ReferralController::class, 'index'])->name('referrals.index');

    Route::get('/wallet', [WalletController::class, 'index'])->name('wallet.index');
    Route::post('/wallet/withdraw', [WalletController::class, 'withdraw'])->name('wallet.withdraw');
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/{orderId}', [OrderController::class, 'show'])->name('orders.show');
    // Chuông thông báo: đánh dấu đã đọc (chỉ thông báo của chính user).
    Route::post('/thong-bao/da-doc-het', [\App\Http\Controllers\UserNotificationController::class, 'readAll'])
        ->middleware('throttle:60,1')->name('notifications.read-all');
    Route::post('/thong-bao/{notification}/da-doc', [\App\Http\Controllers\UserNotificationController::class, 'read'])
        ->whereNumber('notification')->middleware('throttle:120,1')->name('notifications.read');
    // Bật/tắt thông báo đẩy trên thiết bị (ô "Thông báo" trong menu Avatar + dải trong chuông).
    Route::post('/thong-bao/push/bat', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'store'])
        ->middleware('throttle:20,1')->name('notifications.push.subscribe');
    Route::post('/thong-bao/push/tat', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'destroy'])
        ->middleware('throttle:20,1')->name('notifications.push.unsubscribe');
    Route::post('/thong-bao/push/gui-thu', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'testMine'])
        ->middleware('throttle:6,1')->name('notifications.push.test');
    Route::get('/guide', [GuideController::class, 'index'])->name('guide.index');
    Route::get('/guide/link-facebook', [GuideController::class, 'facebookLink'])->name('guide.facebook-link');
    Route::get('/guide/{slug}', [GuideController::class, 'show'])->name('guide.show');

    // === Module Thẻ tín dụng (Giai đoạn 1: skeleton — routing + UI placeholder) ===
    // Tái sử dụng auth + users hiện tại. Không thay đổi cashback/affiliate.
    Route::prefix('thetindung')->name('credit-cards.')->group(function () {
        Route::get('/', [CreditCardController::class, 'index'])->name('index');
        Route::get('/quan-ly-the', [CreditCardController::class, 'manage'])->name('manage');
        Route::get('/danh-muc', [CreditCardController::class, 'categories'])->name('categories');
        // Từ khóa → danh mục (gợi ý cho AI khi đọc ảnh/giọng nói); hệ thống có sẵn bộ mặc định.
        Route::get('/danh-muc/tu-khoa', [CategoryKeywordController::class, 'page'])->name('category-keywords');
        // Sổ thu chi (tab sau Tổng quan); chỉ mở khi người dùng bật ở Cài đặt.
        Route::get('/so-thu-chi', [CashBookController::class, 'page'])->name('cash-book');
        Route::get('/cai-dat/so-thu-chi', [CashBookController::class, 'settingsPage'])->name('cash-book.settings');
        // Báo cáo chi tiêu: danh sách báo cáo đã lưu + tạo/sửa/xem kết quả.
        // `{report}` ràng buộc SỐ để `/bao-cao/tao` và `/bao-cao/{id}/sua` không
        // bị nhầm thành id. Quyền kiểm qua `ReportPolicy`, không lọc ở route.
        Route::get('/bao-cao', [CreditCardReportController::class, 'index'])->name('reports');
        Route::get('/bao-cao/tao', [CreditCardReportController::class, 'create'])->name('reports.create');
        Route::post('/bao-cao', [CreditCardReportController::class, 'store'])->name('reports.store');
        Route::get('/bao-cao/{report}', [CreditCardReportController::class, 'show'])
            ->whereNumber('report')->name('reports.show');
        Route::get('/bao-cao/{report}/export', [CreditCardReportController::class, 'export'])
            ->whereNumber('report')->name('reports.export');
        Route::get('/bao-cao/{report}/sua', [CreditCardReportController::class, 'edit'])
            ->whereNumber('report')->name('reports.edit');
        Route::patch('/bao-cao/{report}', [CreditCardReportController::class, 'update'])
            ->whereNumber('report')->name('reports.update');
        Route::delete('/bao-cao/{report}', [CreditCardReportController::class, 'destroy'])
            ->whereNumber('report')->name('reports.destroy');
        // Lưu chi tiêu theo danh mục của kỳ đang xem thành bộ có tên (dùng ở Tối ưu bộ thẻ).
        Route::post('/bao-cao/{report}/luu-chi-tieu', [SpendingProfileController::class, 'storeFromReport'])
            ->whereNumber('report')->name('reports.spending-profile');
        Route::get('/so-sanh', [CreditCardController::class, 'compare'])->name('compare');
        Route::get('/so-sanh/de-xuat', [CreditCardController::class, 'recommendations'])->name('compare.recommend');
        Route::get('/so-sanh/toi-uu', [CreditCardController::class, 'optimize'])->name('compare.optimize');
        Route::get('/so-sanh/quyen-loi', [CreditCardController::class, 'benefits'])->name('compare.benefits');
        // "Tra cứu" — chỉ đọc: tra chính sách hoàn tiền + MCC từ dữ liệu đã nhập.
        Route::get('/tra-cuu', [CreditCardLookupController::class, 'index'])->name('lookup');
        Route::get('/tra-cuu/chinh-sach', [CreditCardLookupController::class, 'policy'])->name('lookup.policy');
        Route::get('/tra-cuu/mcc', [CreditCardLookupController::class, 'mcc'])->name('lookup.mcc');
        Route::get('/tra-cuu/merchant', [CreditCardLookupController::class, 'merchant'])->name('lookup.merchant');
        Route::get('/tra-cuu/danh-muc', [CreditCardLookupController::class, 'category'])->name('lookup.category');
        // Tài liệu hồ sơ MCC của "Tra cứu thẻ" — file disk private, tải qua
        // endpoint kiểm tra quyền (`lookup.document`). Ràng buộc SỐ để không
        // nuốt các đường tĩnh cùng tiền tố `/tra-cuu`.
        Route::get('/tra-cuu/tai-lieu/{profile}/{document}', [CreditCardLookupController::class, 'document'])
            ->whereNumber('profile')
            ->whereNumber('document')
            ->name('lookup.document');
        Route::get('/cai-dat', [CreditCardController::class, 'settings'])->name('settings');
        Route::get('/chinh-sach', [CreditCardController::class, 'policies'])->name('policies');
        Route::get('/sao-ke', [StatementController::class, 'index'])->name('statements');
        Route::get('/sao-ke/xuat-excel', [StatementController::class, 'export'])->name('statements.export');

        // Lịch sử giao dịch của MỘT thẻ (trang HTML, đọc + sửa nhanh).
        // Thêm giao dịch nằm ở Tổng quan để không phải rời trang tổng quan.
        Route::get('/the/{userCard}/giao-dich', [TransactionHistoryController::class, 'index'])->name('transactions');

        // === Phase 1B/1C: API domain (JSON, thin controller) ===
        // Mọi route dưới đây nằm trong middleware `auth` của group cha. Không
        // nhận `user_id` từ request — scope lấy từ `auth()->id()`.
        //
        // `throttle:credit-card-api` là limiter ĐĂNG KÝ TÊN (AppServiceProvider),
        // KHÔNG phải chuỗi số của `throttle:60,1`. Tên riêng để chắc chắn việc
        // giới hạn này không lan sang group cha — route affiliate, trang khác
        // không dùng limiter này nên không bị ảnh hưởng.
        Route::prefix('api')->name('api.')->middleware('throttle:credit-card-api')->group(function () {
            // Dữ liệu trang Tổng quan (KPI, sắp đến hạn thanh toán, lưới thẻ) — chỉ đọc,
            // cùng hàm dựng với trang HTML `/thetindung`.
            Route::get('/tong-quan', [CreditCardController::class, 'overviewData'])->name('overview');

            // Thẻ tín dụng.
            Route::get('/the', [UserCardController::class, 'index'])->name('cards.index');
            Route::post('/the', [UserCardController::class, 'store'])->name('cards.store');
            Route::patch('/the/thu-tu', [UserCardController::class, 'reorder'])->name('cards.reorder');
            Route::patch('/the/{userCard}', [UserCardController::class, 'update'])->name('cards.update');
            // Đóng thẻ, KHÔNG xoá cứng (dữ liệu lịch sử phải còn).
            Route::delete('/the/{userCard}', [UserCardController::class, 'destroy'])->name('cards.destroy');
            // Xoá thẻ khỏi tài khoản = ẨN (soft delete), dữ liệu lịch sử vẫn giữ.
            Route::delete('/the/{userCard}/an', [UserCardController::class, 'hide'])->name('cards.hide');

            // Bộ chi tiêu theo danh mục đã lưu (tab Tối ưu bộ thẻ).
            Route::get('/chi-tieu-da-luu', [SpendingProfileController::class, 'index'])->name('spending-profiles.index');
            Route::post('/chi-tieu-da-luu', [SpendingProfileController::class, 'store'])->name('spending-profiles.store');
            Route::patch('/chi-tieu-da-luu/{profile}', [SpendingProfileController::class, 'update'])
                ->whereNumber('profile')->name('spending-profiles.update');
            Route::delete('/chi-tieu-da-luu/{profile}', [SpendingProfileController::class, 'destroy'])
                ->whereNumber('profile')->name('spending-profiles.destroy');
            Route::get('/bao-cao/{report}/chi-tieu', [SpendingProfileController::class, 'fromReport'])
                ->whereNumber('report')->name('reports.spending');

            // Danh mục chi tiêu (danh mục hệ thống chỉ đọc).
            Route::get('/danh-muc', [CategoryController::class, 'index'])->name('categories.index');
            Route::post('/danh-muc', [CategoryController::class, 'store'])->name('categories.store');
            Route::patch('/danh-muc/{category}', [CategoryController::class, 'update'])->name('categories.update');
            Route::delete('/danh-muc/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

            // Combo danh mục: đọc combo hệ thống (dùng chung) + CRUD combo riêng.
            // KHÔNG có route xoá — xem `CategoryComboService` (docblock "VÌ SAO KHÔNG
            // CÓ XOÁ"): combo đã được rule tham chiếu thì FK là RESTRICT.
            Route::get('/combo', [CategoryComboController::class, 'index'])->name('combos.index');
            Route::post('/combo', [CategoryComboController::class, 'store'])->name('combos.store');
            Route::patch('/combo/{combo}', [CategoryComboController::class, 'update'])->name('combos.update');

            // Giao dịch nhập tay (cashback do hệ thống tính).
            Route::get('/the/{userCard}/giao-dich', [TransactionController::class, 'index'])->name('transactions.index');
            Route::post('/giao-dich', [TransactionController::class, 'store'])->name('transactions.store');
            // Nhập bằng giọng nói / ảnh: AI chỉ trả dòng NHÁP, lưu vẫn qua `transactions.store`.
            Route::post('/giao-dich/ai-trich-xuat', [TransactionAiController::class, 'extract'])->name('transactions.ai-extract');
            Route::post('/giao-dich/ai-xac-nhan-chi-phi', [TransactionAiController::class, 'acknowledgeCost'])->name('transactions.ai-cost-ack');

            // Từ khóa → danh mục của người dùng (ghi đè lên bộ mặc định của hệ thống).
            Route::get('/tu-khoa', [CategoryKeywordController::class, 'index'])->name('category-keywords.index');
            Route::post('/tu-khoa', [CategoryKeywordController::class, 'store'])->name('category-keywords.store');
            Route::delete('/tu-khoa', [CategoryKeywordController::class, 'destroy'])->name('category-keywords.destroy');
            Route::post('/tu-khoa/khoi-phuc', [CategoryKeywordController::class, 'restore'])->name('category-keywords.restore');
            Route::post('/tu-khoa/dat-lai', [CategoryKeywordController::class, 'reset'])->name('category-keywords.reset');

            // Sổ thu chi: khoản thu/chi KHÔNG qua thẻ (tách khỏi giao dịch thẻ).
            Route::get('/so-thu-chi', [CashBookController::class, 'month'])->name('cash-book.month');
            // Nhập bằng giọng nói / ảnh: AI chỉ trả dòng NHÁP, lưu vẫn qua `cash-book.store`.
            Route::post('/so-thu-chi/ai-trich-xuat', [CashBookAiController::class, 'extract'])->name('cash-book.ai-extract');
            Route::post('/so-thu-chi', [CashBookController::class, 'store'])->name('cash-book.store');
            Route::patch('/so-thu-chi/{entry}', [CashBookController::class, 'update'])->whereNumber('entry')->name('cash-book.update');
            Route::delete('/so-thu-chi/{entry}', [CashBookController::class, 'destroy'])->whereNumber('entry')->name('cash-book.destroy');
            Route::patch('/cai-dat/so-thu-chi', [CashBookController::class, 'toggle'])->name('settings.cash-book.update');
            Route::patch('/giao-dich/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
            Route::delete('/giao-dich/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');

            // Sao kê THỰC TẾ (số đọc trên bảng kê ngân hàng) — KHÁC lịch sử
            // giao dịch ở trên. Trang HTML `/thetindung/sao-ke` và API đọc
            // dưới đây cùng gọi một hàm dựng dữ liệu nên không thể lệch nhau.
            Route::get('/sao-ke', [StatementController::class, 'apiIndex'])->name('statements.index');
            Route::post('/the/{userCard}/sao-ke', [StatementController::class, 'store'])->name('statements.store');
            Route::patch('/sao-ke/{statement}', [StatementController::class, 'update'])->name('statements.update');
            // Trạng thái thanh toán: action RIÊNG, không nhét vào `statements.update`.
            // Sửa tiền chặn kỳ đã chốt còn đánh dấu "đã trả" thì không (xem
            // `CreditCardStatementPolicy::updatePayment()`) — dùng chung endpoint sẽ
            // phải nới lỏng luôn quyền sửa tiền.
            Route::patch('/sao-ke/{statement}/thanh-toan', [StatementController::class, 'updatePayment'])->name('statements.payment.update');
            // Cùng việc, nhưng theo KỲ: kỳ chưa có dòng sao kê thì chưa có `{statement}`
            // để đưa vào URL. Đây là đường để đánh dấu "đã trả" TRƯỚC khi nhập số liệu
            // — service tự tạo dòng 0/0/0. Cùng bộ quy tắc, cùng service, chỉ khác cách
            // chỉ định mục tiêu (kỳ thay vì dòng).
            Route::patch('/the/{userCard}/sao-ke/thanh-toan', [StatementController::class, 'updatePaymentForPeriod'])->name('statements.payment.update-period');
            Route::delete('/sao-ke/{statement}', [StatementController::class, 'destroy'])->name('statements.destroy');

            // MỐC CHI TIÊU LŨY KẾ KỲ TRƯỚC của thẻ — phục vụ tab "Phí thường niên
            // và chi tiêu tích lũy" ở trang Sao kê. Ghi có nhật ký (bảng
            // `credit_card_cumulative_spend_updates`); quyền qua `UserCardPolicy::update`.
            // KHÔNG phải nghiệp vụ sao kê nên đứng riêng, không nhét vào
            // `statements.update`.
            Route::patch('/the/{userCard}/chi-tieu-luy-ke', [AnnualFeeController::class, 'update'])->name('cumulative-spend.update');

            // Ghi chú riêng cho THẺ (chung mọi kỳ): số TK thanh toán, mật khẩu sao kê… Lưu mã hoá.
            Route::patch('/the/{userCard}/ghi-chu', [StatementController::class, 'updateCardNote'])->name('cards.note.update');

            // Thiết lập CHUNG của user (nhắc thanh toán trước mấy ngày). Route phẳng
            // không có `{id}`: dòng thiết lập luôn thuộc `auth()->id()`, không bao
            // giờ chỉ định theo id trên URL nên không có policy và không có đường nào
            // chạm vào thiết lập của người khác.
            Route::patch('/cai-dat/nhac-thanh-toan', [CreditCardSettingController::class, 'update'])->name('settings.payment-reminder.update');
            // Đơn vị số tiền (VND | THOUSAND_VND) — cùng lập luận: route phẳng,
            // dòng thiết lập luôn thuộc `auth()->id()`, không có `{id}` để chạm
            // vào thiết lập của người khác, và không có số tiền nào trong payload
            // (đơn vị chỉ đổi cách hiển thị, DB vẫn lưu VND).
            Route::patch('/cai-dat/don-vi-tien', [CreditCardSettingController::class, 'updateMoneyUnit'])->name('settings.money-unit.update');

            // === Phase 1C: cấu hình policy cashback ===
            //
            // Route mang `userCard` dùng `Policy::forCard()` nên version của thẻ
            // khác trả 404 (không lộ ra việc id tồn tại). Bậc và rule dùng route
            // phẳng vì quyền của chúng đã resolve được qua chuỗi
            // tier → policyVersion → userCard → user_id (xem PolicyTierPolicy).
            Route::get('/the/{userCard}/chinh-sach', [PolicyController::class, 'index'])->name('policies.index');
            Route::post('/the/{userCard}/chinh-sach', [PolicyController::class, 'store'])->name('policies.store');
            Route::get('/the/{userCard}/chinh-sach/{policy}', [PolicyController::class, 'show'])->name('policies.show');
            Route::patch('/the/{userCard}/chinh-sach/{policy}', [PolicyController::class, 'update'])->name('policies.update');
            Route::post('/the/{userCard}/chinh-sach/phien-ban', [PolicyController::class, 'storeVersion'])->name('policies.versions.store');
            Route::post('/the/{userCard}/chinh-sach/mau', [PolicyController::class, 'storeTemplate'])->name('policies.templates.store');
            // Lịch sử chính sách hoàn tiền của thẻ (chỉ đọc). Đặt TRƯỚC
            // `chinh-sach/{policy}` để không bị nhầm `/thu-tu`/`/phien-ban`... thành id.
            Route::get('/the/{userCard}/lich-su-chinh-sach', [PolicyController::class, 'history'])->name('policies.history');
            // Ánh xạ MCC → danh mục của chính sách (chỉ đọc; Admin sửa qua route admin).
            Route::get('/the/{userCard}/anh-xa-mcc', [\App\Http\Controllers\CreditCard\MccCategoryMapController::class, 'forCard'])->name('mcc-maps.card');
            Route::get('/mau-chinh-sach/{template}/anh-xa-mcc', [\App\Http\Controllers\CreditCard\MccCategoryMapController::class, 'forTemplate'])
                ->whereNumber('template')->name('mcc-maps.template');

            // Mẫu chính sách: chỉ đọc. Mẫu mới tạo bằng `policies.templates.store`.
            Route::get('/mau-chinh-sach', [PolicyTemplateController::class, 'index'])->name('templates.index');
            Route::get('/mau-chinh-sach/{template}', [PolicyTemplateController::class, 'show'])->name('templates.show');

            // Bậc chi tiêu.
            Route::get('/chinh-sach/{policy}/bac', [TierController::class, 'index'])->name('tiers.index');
            Route::post('/chinh-sach/{policy}/bac', [TierController::class, 'store'])->name('tiers.store');
            Route::patch('/bac/{tier}', [TierController::class, 'update'])->name('tiers.update');
            Route::delete('/bac/{tier}', [TierController::class, 'destroy'])->name('tiers.destroy');
            Route::post('/bac/{tier}/nhan-ban', [TierController::class, 'clone'])->name('tiers.clone');

            // Quy tắc cashback theo danh mục.
            Route::get('/bac/{tier}/quy-tac', [CategoryRuleController::class, 'index'])->name('rules.index');
            Route::post('/bac/{tier}/quy-tac', [CategoryRuleController::class, 'store'])->name('rules.store');
            Route::patch('/quy-tac/{rule}', [CategoryRuleController::class, 'update'])->name('rules.update');
            Route::delete('/quy-tac/{rule}', [CategoryRuleController::class, 'destroy'])->name('rules.destroy');
            Route::post('/quy-tac/{rule}/nhan-ban', [CategoryRuleController::class, 'clone'])->name('rules.clone');
        });
    });
});

require __DIR__.'/auth.php';

Route::prefix('api/extension')->group(function () {
    Route::get('/jobs', [AffiliateJobController::class, 'jobs']);
    Route::post('/results', [AffiliateJobController::class, 'result']);
});

Route::middleware('auth')->group(function () {
    Route::get('/api/link-request/{id}', [LinkRequestController::class, 'show']);
});

// TEST/DEVELOPMENT price comparison catalog endpoint.
// Luôn khoá sau auth + Admin|Operator, KHÔNG phụ thuộc APP_ENV: máy chủ thật chạy
// APP_ENV=local nên điều kiện "chỉ khoá khi production" trước đây để ngỏ cho khách.
Route::prefix('api/price-comparison')->middleware(['auth', 'role:Admin|Operator'])->group(function () {
    Route::get('/', [PriceComparisonController::class, 'searchAll']);
    Route::get('/coop', [PriceComparisonController::class, 'search']);
    Route::get('/bhx', [PriceComparisonController::class, 'searchBhx']);
    Route::get('/kingfoodmart', [PriceComparisonController::class, 'searchKingfoodmart']);
    Route::get('/winmart', [PriceComparisonController::class, 'searchWinmart']);
    Route::get('/affiliate-search-links', [PriceComparisonController::class, 'affiliateSearchLinks']);
});

Route::get('/so-sanh-gia', [App\Http\Controllers\PriceComparisonController::class, 'index'])->name('price-comparison.index');

Route::get('/tin-tuc-khuyen-mai', [PromotionNewsController::class, 'index'])
    ->name('promotion-news.index');
Route::get('/tin-tuc-khuyen-mai/{source}', [PromotionNewsController::class, 'source'])
    ->where('source', '[A-Za-z0-9_-]+')
    ->name('promotion-news.source');

// Link trong thông báo trang chủ: đếm lượt bấm rồi chuyển tới URL admin đặt.
Route::get('/tb/{announcement}', App\Http\Controllers\AnnouncementClickController::class)
    ->whereNumber('announcement')
    ->middleware('throttle:60,1')
    ->name('announcements.click');

// CSS/JS của bản build cũ (trang HTML cũ còn trong tab iPhone) → chuyển sang file hiện tại.
// Không cần session/cookie nên bỏ nhóm middleware web.
Route::get('/build/assets/{file}', App\Http\Controllers\StaleBuildAssetController::class)
    ->where('file', '[A-Za-z0-9_.-]+')
    ->withoutMiddleware('web')
    ->name('build.stale-asset');

// Service worker báo đã nhận push (chỉ ghi log dò lỗi). Không bắt đăng nhập vì SW có thể không kèm cookie.
Route::get('/admin/push/received', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'received'])
    ->middleware('throttle:30,1')
    ->name('admin.push.received');

Route::middleware(['auth'])->prefix('admin')->name('admin.')->group(function () {
    // Duyệt rút tiền trên điện thoại (VietQR) — link này được gửi qua Zalo OA.
    Route::get('/rut-tien', [App\Http\Controllers\Admin\PayoutController::class, 'index'])
        ->middleware('permission:withdrawals.view')
        ->name('payouts.index');
    Route::post('/rut-tien/{withdrawRequest}/da-chuyen', [App\Http\Controllers\Admin\PayoutController::class, 'complete'])
        ->middleware('permission:withdrawals.manage')
        ->name('payouts.complete');
    Route::post('/rut-tien/{withdrawRequest}/tu-choi', [App\Http\Controllers\Admin\PayoutController::class, 'reject'])
        ->middleware('permission:withdrawals.manage')
        ->name('payouts.reject');
    Route::post('/push/subscribe', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'store'])
        ->middleware('permission:withdrawals.view')
        ->name('push.subscribe');
    Route::post('/push/unsubscribe', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'destroy'])
        ->middleware('permission:withdrawals.view')
        ->name('push.unsubscribe');
    Route::post('/push/check', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'check'])
        ->middleware(['permission:withdrawals.view', 'throttle:30,1'])
        ->name('push.check');
    Route::post('/push/client-error', [App\Http\Controllers\Admin\PushSubscriptionController::class, 'clientError'])
        ->middleware(['permission:withdrawals.view', 'throttle:10,1'])
        ->name('push.client-error');
    Route::post('/push/test',[App\Http\Controllers\Admin\PushSubscriptionController::class, 'test'])
        ->middleware(['permission:withdrawals.view', 'throttle:6,1'])
        ->name('push.test');

    Route::get('/withdraw-requests', [WithdrawRequestController::class, 'index'])
        ->middleware('permission:withdrawals.view')
        ->name('withdraw-requests.index');
    Route::post('/withdraw-requests/bulk-complete', [WithdrawRequestController::class, 'bulkComplete'])
        ->middleware('permission:withdrawals.manage')
        ->name('withdraw-requests.bulk-complete');
    Route::post('/withdraw-requests/{withdrawRequest}/complete', [WithdrawRequestController::class, 'complete'])
        ->middleware('permission:withdrawals.manage')
        ->name('withdraw-requests.complete');
    Route::post('/withdraw-requests/{withdrawRequest}/reject', [WithdrawRequestController::class, 'reject'])
        ->middleware('permission:withdrawals.manage')
        ->name('withdraw-requests.reject');

    Route::get('/affiliate-short-link', [AffiliateShortLinkController::class, 'index'])
        ->middleware('role:Admin|Operator')
        ->name('affiliate-short-link.index');
    Route::post('/affiliate-short-link', [AffiliateShortLinkController::class, 'store'])
        ->middleware('role:Admin|Operator')
        ->name('affiliate-short-link.store');

    // Tạo link affiliate HÀNG LOẠT từ một đoạn văn bản (đổi mọi link sản phẩm trong đoạn).
    Route::get('/bulk-links', [App\Http\Controllers\Admin\BulkLinkController::class, 'index'])
        ->middleware('role:Admin|Operator')
        ->name('bulk-links.index');
    Route::post('/bulk-links', [App\Http\Controllers\Admin\BulkLinkController::class, 'convert'])
        ->middleware(['role:Admin|Operator', 'throttle:30,1'])
        ->name('bulk-links.convert');

    Route::get('/tiktok-order-sync', [OrderSyncController::class, 'index'])
        ->middleware('role:Admin|Operator')
        ->name('tiktok-order-sync.index');
    Route::post('/tiktok-order-sync', [OrderSyncController::class, 'sync'])
        ->middleware('role:Admin|Operator')
        ->name('tiktok-order-sync.sync');
    Route::post('/tiktok-order-sync/reel-suspects/ack', [OrderSyncController::class, 'acknowledgeReelSuspect'])
        ->middleware(['role:Admin|Operator', 'throttle:30,1'])
        ->name('tiktok-order-sync.reel-suspect-ack');
    Route::post('/tiktok-order-sync/shopeefood-cookie', [OrderSyncController::class, 'importShopeeFoodCookie'])
        ->middleware('role:Admin')
        ->name('tiktok-order-sync.shopeefood-cookie.import');
    Route::post('/tiktok-order-sync/shopeefood-cookie/test', [OrderSyncController::class, 'testShopeeFoodCookie'])
        ->middleware('role:Admin')
        ->name('tiktok-order-sync.shopeefood-cookie.test');

    Route::get('/affiliate-config', [AffiliateConfigController::class, 'index'])
        ->middleware('role:Admin')
        ->name('affiliate-config.index');
    Route::put('/affiliate-config', [AffiliateConfigController::class, 'update'])
        ->middleware('role:Admin')
        ->name('affiliate-config.update');
    Route::put('/affiliate-config/providers/{platform}', [AffiliateConfigController::class, 'updateProvider'])
        ->middleware('role:Admin')
        ->whereIn('platform', ['shopee', 'tiktok', 'lazada', 'shopeefood'])
        ->name('affiliate-config.provider.update');

    // Quản lý tài khoản Affiliate ID theo sàn + gán tài khoản cho từng người dùng.
    Route::get('/affiliate-accounts', [AffiliateAccountController::class, 'index'])
        ->middleware('role:Admin')
        ->name('affiliate-accounts.index');
    Route::post('/affiliate-accounts', [AffiliateAccountController::class, 'store'])
        ->middleware('role:Admin')
        ->name('affiliate-accounts.store');
    // Phải khai báo TRƯỚC `/affiliate-accounts/{account}` để "channels" không bị hiểu là id.
    Route::put('/affiliate-accounts/channels', [AffiliateAccountController::class, 'updateChannels'])
        ->middleware('role:Admin')
        ->name('affiliate-accounts.channels');
    Route::put('/affiliate-accounts/{account}', [AffiliateAccountController::class, 'update'])
        ->middleware('role:Admin')
        ->name('affiliate-accounts.update');
    Route::delete('/affiliate-accounts/{account}', [AffiliateAccountController::class, 'destroy'])
        ->middleware('role:Admin')
        ->name('affiliate-accounts.destroy');
    Route::put('/users/{user}/affiliate-accounts', [AffiliateAccountController::class, 'assign'])
        ->middleware('role:Admin')
        ->name('users.affiliate-accounts.assign');

    // Bảng giá Gemini + hệ số tính phí khách + thống kê chi phí AI nhập giao dịch thẻ.
    Route::get('/gemini-pricing', [GeminiPricingController::class, 'index'])
        ->middleware('role:Admin')
        ->name('gemini-pricing.index');
    Route::put('/gemini-pricing', [GeminiPricingController::class, 'update'])
        ->middleware('role:Admin')
        ->name('gemini-pricing.update');

    // Yêu cầu xóa dữ liệu Facebook/Instagram (từ trang công khai /data-deletion): Admin duyệt và xử lý.
    Route::middleware('role:Admin')->prefix('data-deletion')->name('data-deletion.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\DataDeletionRequestController::class, 'index'])->name('index');
        Route::get('/{deletionRequest}', [App\Http\Controllers\Admin\DataDeletionRequestController::class, 'show'])
            ->whereNumber('deletionRequest')->name('show');
        Route::post('/{deletionRequest}/process', [App\Http\Controllers\Admin\DataDeletionRequestController::class, 'process'])
            ->whereNumber('deletionRequest')->middleware('throttle:10,1')->name('process');
        Route::post('/{deletionRequest}/reject', [App\Http\Controllers\Admin\DataDeletionRequestController::class, 'reject'])
            ->whereNumber('deletionRequest')->name('reject');
    });

    // Chọn phiên bản giao diện trang chủ/menu (1 = hiện tại, 2 = mới) + bật/tắt hàng Facebook/Instagram.
    Route::get('/ui-version', [App\Http\Controllers\Admin\UiVersionController::class, 'index'])
        ->middleware('role:Admin')
        ->name('ui-version.index');
    Route::put('/ui-version', [App\Http\Controllers\Admin\UiVersionController::class, 'update'])
        ->middleware('role:Admin')
        ->name('ui-version.update');

    // Cập nhật link cào xu Shopee hiển thị trong thông báo trên trang chủ.
    Route::get('/shopee-fashion-alert-config', [ShopeeFashionAlertConfigController::class, 'index'])
        ->middleware('role:Admin')
        ->name('shopee-fashion-alert-config.index');
    Route::put('/shopee-fashion-alert-config', [ShopeeFashionAlertConfigController::class, 'update'])
        ->middleware('role:Admin')
        ->name('shopee-fashion-alert-config.update');
    Route::post('/shopee-fashion-alert-config/display-url', [ShopeeFashionAlertConfigController::class, 'generateDisplayUrl'])
        ->middleware(['role:Admin', 'throttle:20,1'])
        ->name('shopee-fashion-alert-config.display-url');

    Route::post('/affiliate-config/rules', [AffiliateDetectRuleController::class, 'store'])
        ->middleware('role:Admin')
        ->name('affiliate-config.rules.store');
    Route::put('/affiliate-config/rules/{rule}', [AffiliateDetectRuleController::class, 'update'])
        ->middleware('role:Admin')
        ->name('affiliate-config.rules.update');
    Route::delete('/affiliate-config/rules/{rule}', [AffiliateDetectRuleController::class, 'destroy'])
        ->middleware('role:Admin')
        ->name('affiliate-config.rules.destroy');

    Route::post('/affiliate-config/accesstrade', [AccessTradeConfigController::class, 'update'])
        ->middleware('role:Admin')
        ->name('affiliate-config.accesstrade.update');
    Route::post('/affiliate-config/accesstrade/test', [AccessTradeConfigController::class, 'test'])
        ->middleware('role:Admin')
        ->name('affiliate-config.accesstrade.test');

    Route::get('/finance', [FinanceController::class, 'index'])
        ->middleware('permission:withdrawals.view')
        ->name('finance.index');

    Route::get('/server-stats', App\Http\Controllers\Admin\ServerStatsController::class)
        ->middleware(['role:Admin', 'throttle:30,1'])
        ->name('server-stats');

    Route::get('/thong-ke-truy-cap', [App\Http\Controllers\Admin\UsageStatsController::class, 'index'])
        ->middleware('role:Admin|Operator')
        ->name('usage-stats.index');

    Route::get('/best-seller', [App\Http\Controllers\Admin\BestSellerController::class, 'index'])
        ->middleware('role:Admin')
        ->name('best-sellers.index');

    Route::get('/referrals/statistics', [ReferralController::class, 'statistics'])
        ->middleware('permission:users.view')
        ->name('referrals.statistics');

    Route::get('/users', [UserController::class, 'index'])
        ->middleware('permission:users.view')
        ->name('users.index');
    Route::get('/users/{user}', [UserController::class, 'show'])
        ->middleware('permission:users.view')
        ->name('users.show');

    Route::post('/users/{user}/wallet-adjust', [UserController::class, 'adjustWallet'])
        ->middleware('permission:users.manage')
        ->name('users.wallet-adjust');

    // Admin đặt mật khẩu mới cho người dùng (khi họ không nhận được email Quên mật khẩu).
    Route::post('/users/{user}/dat-lai-mat-khau', App\Http\Controllers\Admin\UserPasswordResetController::class)
        ->middleware(['role:Admin', 'throttle:10,1'])->name('users.reset-password');

    // Yêu cầu xoá tài khoản: Admin duyệt (ẩn danh + khoá, giữ sổ ví) hoặc từ chối.
    Route::post('/users/{user}/dong-tai-khoan', [App\Http\Controllers\Admin\AccountDeletionController::class, 'close'])
        ->middleware(['role:Admin', 'throttle:10,1'])->name('users.close-account');
    Route::post('/users/{user}/tu-choi-xoa', [App\Http\Controllers\Admin\AccountDeletionController::class, 'reject'])
        ->middleware('role:Admin')->name('users.reject-deletion');

    // Gửi tin tới chuông thông báo của người dùng: tất cả / một nhóm / từng người.
    Route::middleware('role:Admin')->prefix('gui-tin-nhan')->name('messages.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\AdminMessageController::class, 'index'])->name('index');
        Route::get('/tim-nguoi-dung', [App\Http\Controllers\Admin\AdminMessageController::class, 'searchUsers'])
            ->middleware('throttle:60,1')->name('search-users');
        Route::post('/', [App\Http\Controllers\Admin\AdminMessageController::class, 'store'])
            ->middleware('throttle:10,1')->name('store');
        Route::post('/gui-thu', [App\Http\Controllers\Admin\AdminMessageController::class, 'test'])
            ->middleware('throttle:10,1')->name('test');
        Route::post('/{message}/thu-hoi', [App\Http\Controllers\Admin\AdminMessageController::class, 'revoke'])
            ->whereNumber('message')->name('revoke');
    });

    Route::get('/promotion-news', [App\Http\Controllers\Admin\PromotionNewsController::class, 'index'])
        ->middleware('role:Admin|Operator')
        ->name('promotion-news.index');
    Route::get('/promotion-news/create', [App\Http\Controllers\Admin\PromotionNewsController::class, 'create'])
        ->middleware('role:Admin|Operator')
        ->name('promotion-news.create');
    Route::post('/promotion-news', [App\Http\Controllers\Admin\PromotionNewsController::class, 'store'])
        ->middleware('role:Admin|Operator')
        ->name('promotion-news.store');
    Route::get('/promotion-news/{promotionNews}/edit', [App\Http\Controllers\Admin\PromotionNewsController::class, 'edit'])
        ->middleware('role:Admin|Operator')
        ->name('promotion-news.edit');
    Route::put('/promotion-news/{promotionNews}', [App\Http\Controllers\Admin\PromotionNewsController::class, 'update'])
        ->middleware('role:Admin|Operator')
        ->name('promotion-news.update');
    Route::post('/promotion-news/{promotionNews}/toggle', [App\Http\Controllers\Admin\PromotionNewsController::class, 'toggle'])
        ->middleware('role:Admin|Operator')
        ->name('promotion-news.toggle');
    Route::delete('/promotion-news/{promotionNews}', [App\Http\Controllers\Admin\PromotionNewsController::class, 'destroy'])
        ->middleware('role:Admin|Operator')
        ->name('promotion-news.destroy');

    // Thông báo ngắn trên trang chủ hoàn tiền (trên dòng mời chọn thẻ).
    Route::middleware('role:Admin|Operator')->group(function () {
        Route::get('/announcements', [App\Http\Controllers\Admin\AnnouncementController::class, 'index'])
            ->name('announcements.index');
        Route::get('/announcements/create', [App\Http\Controllers\Admin\AnnouncementController::class, 'create'])
            ->name('announcements.create');
        Route::post('/announcements', [App\Http\Controllers\Admin\AnnouncementController::class, 'store'])
            ->name('announcements.store');
        Route::get('/announcements/{announcement}/edit', [App\Http\Controllers\Admin\AnnouncementController::class, 'edit'])
            ->name('announcements.edit');
        Route::put('/announcements/{announcement}', [App\Http\Controllers\Admin\AnnouncementController::class, 'update'])
            ->name('announcements.update');
        Route::post('/announcements/{announcement}/toggle', [App\Http\Controllers\Admin\AnnouncementController::class, 'toggle'])
            ->name('announcements.toggle');
        Route::delete('/announcements/{announcement}', [App\Http\Controllers\Admin\AnnouncementController::class, 'destroy'])
            ->name('announcements.destroy');

        // Kho Reels Facebook/Instagram để comment link hoàn tiền.
        Route::get('/social-reels', [App\Http\Controllers\Admin\SocialReelController::class, 'index'])
            ->name('social-reels.index');
        // Hàng chờ comment: admin gộp link và đăng tay bằng Page.
        Route::get('/social-reels/queue', [App\Http\Controllers\Admin\SocialReelController::class, 'queue'])
            ->name('social-reels.queue');
        Route::get('/social-reels/queue/status', [App\Http\Controllers\Admin\SocialReelController::class, 'queueStatus'])
            ->name('social-reels.queue-status');
        Route::post('/social-reels/queue/posted', [App\Http\Controllers\Admin\SocialReelController::class, 'markPosted'])
            ->middleware('throttle:30,1')
            ->name('social-reels.queue-posted');
        Route::post('/social-reels/queue/requeue', [App\Http\Controllers\Admin\SocialReelController::class, 'requeue'])
            ->middleware('throttle:30,1')
            ->name('social-reels.queue-requeue');
        Route::put('/social-reels/bot', [App\Http\Controllers\Admin\SocialReelController::class, 'updateBot'])
            ->middleware('role:Admin')
            ->name('social-reels.bot');
        Route::post('/social-reels/bot/token', [App\Http\Controllers\Admin\SocialReelController::class, 'botToken'])
            ->middleware(['role:Admin', 'throttle:5,1'])
            ->name('social-reels.bot-token');
        Route::put('/social-reels/account', [App\Http\Controllers\Admin\SocialReelController::class, 'switchAccount'])
            ->middleware('role:Admin')
            ->name('social-reels.account');
        Route::put('/social-reels/pick', [App\Http\Controllers\Admin\SocialReelController::class, 'updatePick'])
            ->middleware('role:Admin')
            ->name('social-reels.pick');
        Route::put('/social-reels/bot/target', [App\Http\Controllers\Admin\SocialReelController::class, 'updateBotTarget'])
            ->middleware(['role:Admin', 'throttle:20,1'])
            ->name('social-reels.bot-target');
        Route::post('/social-reels/bot/command', [App\Http\Controllers\Admin\SocialReelController::class, 'botCommand'])
            ->middleware(['role:Admin', 'throttle:10,1'])
            ->name('social-reels.bot-command');
        Route::post('/social-reels', [App\Http\Controllers\Admin\SocialReelController::class, 'store'])
            ->name('social-reels.store');
        Route::put('/social-reels/settings', [App\Http\Controllers\Admin\SocialReelController::class, 'updateSettings'])
            ->middleware('role:Admin')
            ->name('social-reels.settings');
        Route::put('/social-reels/promo', [App\Http\Controllers\Admin\SocialReelController::class, 'updatePromo'])
            ->middleware('role:Admin')
            ->name('social-reels.promo');
        Route::post('/social-reels/connect', [App\Http\Controllers\Admin\SocialReelController::class, 'connect'])
            ->middleware(['role:Admin', 'throttle:5,1'])
            ->name('social-reels.connect');
        Route::post('/social-reels/scan', [App\Http\Controllers\Admin\SocialReelController::class, 'scan'])
            ->middleware('throttle:10,1')
            ->name('social-reels.scan');
        Route::post('/social-reels/scan/import', [App\Http\Controllers\Admin\SocialReelController::class, 'importScan'])
            ->name('social-reels.scan-import');
        Route::post('/social-reels/{reel}/test-comment', [App\Http\Controllers\Admin\SocialReelController::class, 'testComment'])
            ->middleware(['role:Admin', 'throttle:5,1'])
            ->name('social-reels.test-comment');
        Route::put('/social-reels/template', [App\Http\Controllers\Admin\SocialReelController::class, 'updateTemplate'])
            ->middleware('role:Admin')
            ->name('social-reels.template');
        Route::put('/social-reels/{reel}/keywords',[App\Http\Controllers\Admin\SocialReelController::class, 'updateKeywords'])
            ->middleware('role:Admin')
            ->name('social-reels.keywords');
        Route::post('/social-reels/api-test',[App\Http\Controllers\Admin\SocialReelController::class, 'apiTest'])
            ->middleware(['role:Admin', 'throttle:5,1'])
            ->name('social-reels.api-test');
        Route::post('/social-reels/bulk',[App\Http\Controllers\Admin\SocialReelController::class, 'bulkStore'])
            ->middleware('throttle:10,1')
            ->name('social-reels.bulk');
        Route::post('/social-reels/{reel}/verify', [App\Http\Controllers\Admin\SocialReelController::class, 'verify'])
            ->middleware('throttle:20,1')
            ->name('social-reels.verify');
        Route::post('/social-reels/{reel}/toggle', [App\Http\Controllers\Admin\SocialReelController::class, 'toggle'])
            ->name('social-reels.toggle');
        Route::delete('/social-reels/{reel}', [App\Http\Controllers\Admin\SocialReelController::class, 'destroy'])
            ->name('social-reels.destroy');
    });

    // === Quản trị "Chính sách hoàn tiền hệ thống" (Credit Card) ===
    // Trang Blade đổ dữ liệu; mọi ghi (tạo mới / đổi version / sửa metadata) gọi
    // JSON API bên dưới qua fetch — giống kiến trúc trang + JSON API của module user.
    // Người dùng thẻ tín dụng: số thẻ + số giao dịch đã nhập của từng người (chỉ Admin).
    Route::get('/credit-card/users', [App\Http\Controllers\Admin\CreditCard\CreditCardUserAdminController::class, 'index'])
        ->middleware('role:Admin')
        ->name('credit-card.users.index');

    // Lưu ý hồ sơ: thông tin còn thiếu của từng mẫu thẻ + ghi chú admin tự sửa.
    Route::get('/credit-card/profile-notes', [App\Http\Controllers\Admin\CreditCard\ProfileNoteAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.profile-notes.index');
    Route::patch('/credit-card/profile-notes/{template}', [App\Http\Controllers\Admin\CreditCard\ProfileNoteAdminController::class, 'update'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.profile-notes.update');
    Route::patch('/credit-card/profile-notes/{template}/specs', [App\Http\Controllers\Admin\CreditCard\ProfileNoteAdminController::class, 'updateSpecs'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.profile-notes.specs');

    // Thông tin mở thẻ: Sale chung (SĐT/Zalo) + link "Mở thẻ online" từng mẫu thẻ (trang Lựa chọn thẻ).
    Route::get('/credit-card/open-info', [App\Http\Controllers\Admin\CreditCard\CardOpeningInfoAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.open-info.index');
    Route::patch('/credit-card/open-info/sale', [App\Http\Controllers\Admin\CreditCard\CardOpeningInfoAdminController::class, 'updateSale'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.open-info.sale');
    Route::patch('/credit-card/open-info/links', [App\Http\Controllers\Admin\CreditCard\CardOpeningInfoAdminController::class, 'updateLinks'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.open-info.links');

    Route::get('/credit-card/policies', [SystemPolicyAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card-policies.index');
    Route::get('/credit-card/policies/create', [SystemPolicyAdminController::class, 'create'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card-policies.create');
    Route::get('/credit-card/policies/{template}', [SystemPolicyAdminController::class, 'show'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card-policies.show');
    Route::get('/credit-card/policies/{template}/edit', [SystemPolicyAdminController::class, 'edit'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card-policies.edit');
    // Editor clone (GET, KHÔNG ghi DB): mở trang "Chỉnh sửa" hydrate từ nguồn.
    Route::get('/credit-card/system-policies/{template}/clone', [SystemPolicyAdminController::class, 'cloneForm'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-policies.clone');

    // JSON API cho editor admin. `throttle:credit-card-admin-api` là limiter RIÊNG
    // (AppServiceProvider), KHÔNG dùng chung bộ đếm với limiter `credit-card-api`
    // của user — admin không làm nghẽn user và ngược lại.
    Route::prefix('credit-card/api')->name('credit-card-policies.api.')
        ->middleware('throttle:credit-card-admin-api')
        ->group(function () {
            Route::get('/policies', [SystemPolicyApiController::class, 'index'])
                ->middleware('permission:credit-cards.view')
                ->name('index');
            Route::post('/policies', [SystemPolicyApiController::class, 'store'])
                ->middleware('permission:credit-cards.manage')
                ->name('store');
            Route::get('/policies/{template}', [SystemPolicyApiController::class, 'show'])
                ->middleware('permission:credit-cards.view')
                ->name('show');
            Route::get('/policies/{template}/versions', [SystemPolicyApiController::class, 'versions'])
                ->middleware('permission:credit-cards.view')
                ->name('versions');
            Route::post('/policies/{template}/versions', [SystemPolicyApiController::class, 'storeVersion'])
                ->middleware('permission:credit-cards.manage')
                ->name('versions.store');
            Route::post('/system-policies/{template}/clone', [SystemPolicyApiController::class, 'clone'])
                ->middleware('permission:credit-cards.manage')
                ->name('clone');
            Route::patch('/policies/{template}/versions/{version}', [SystemPolicyApiController::class, 'updateVersion'])
                ->middleware('permission:credit-cards.manage')
                ->name('versions.update');
            Route::delete('/policies/{template}/versions/{version}', [SystemPolicyApiController::class, 'destroyVersion'])
                ->middleware('permission:credit-cards.manage')
                ->name('versions.destroy');
            Route::post('/policies/{template}/default', [SystemPolicyApiController::class, 'setDefaultVersion'])
                ->middleware('permission:credit-cards.manage')
                ->name('default.store');
            Route::patch('/policies/{template}', [SystemPolicyApiController::class, 'update'])
                ->middleware('permission:credit-cards.manage')
                ->name('update');
        });

    // === Quản trị "Danh mục hệ thống" (Credit Card) ===
    // Thêm mới, đổi tên, sắp xếp lại và xoá CÓ HÀNG RÀO (chỉ khi chưa bị tham
    // chiếu). KHÔNG có ẩn/khôi phục. Đọc dùng `credit-cards.view`, ghi dùng
    // `credit-cards.manage` (permission có sẵn).
    Route::get('/credit-card/system-categories', [SystemCategoryAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.system-categories.index');
    Route::post('/credit-card/system-categories', [SystemCategoryAdminController::class, 'store'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-categories.store');
    Route::patch('/credit-card/system-categories/{category}', [SystemCategoryAdminController::class, 'update'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-categories.update');
    Route::post('/credit-card/system-categories/reorder', [SystemCategoryAdminController::class, 'reorder'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-categories.reorder');
    Route::delete('/credit-card/system-categories/{category}', [SystemCategoryAdminController::class, 'destroy'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-categories.destroy');

    // System Combo
    Route::get('/credit-card/system-combos', [SystemComboAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.system-combos.index');
    Route::post('/credit-card/system-combos', [SystemComboAdminController::class, 'store'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-combos.store');
    Route::patch('/credit-card/system-combos/{combo}', [SystemComboAdminController::class, 'update'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-combos.update');
    Route::delete('/credit-card/system-combos/{combo}', [SystemComboAdminController::class, 'destroy'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.system-combos.destroy');

    // === Quản trị "Mẫu điều kiện hoàn tiền đặc biệt" (Credit Card) ===
    // Master data: admin soạn bộ điều kiện ⇒ user chọn → hệ thống DEEP-CLONE vào
    // policy version của thẻ. Trang Blade đổ dữ liệu; ghi đi qua JSON API dưới.
    Route::get('/credit-card/spend-qualifications', [SpendQualificationAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.spend-qualifications.index');
    Route::get('/credit-card/spend-qualifications/create', [SpendQualificationAdminController::class, 'create'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.spend-qualifications.create');
    Route::get('/credit-card/spend-qualifications/{template}', [SpendQualificationAdminController::class, 'show'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.spend-qualifications.show');
    Route::get('/credit-card/spend-qualifications/{template}/edit', [SpendQualificationAdminController::class, 'edit'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.spend-qualifications.edit');

    Route::prefix('credit-card/api/spend-qualifications')->name('credit-card.spend-qualifications.api.')
        ->middleware('throttle:credit-card-admin-api')
        ->group(function () {
            Route::get('/', [SpendQualificationTemplateApiController::class, 'index'])
                ->middleware('permission:credit-cards.view')
                ->name('index');
            Route::post('/', [SpendQualificationTemplateApiController::class, 'store'])
                ->middleware('permission:credit-cards.manage')
                ->name('store');
            Route::get('/{template}', [SpendQualificationTemplateApiController::class, 'show'])
                ->middleware('permission:credit-cards.view')
                ->name('show');
            Route::patch('/{template}', [SpendQualificationTemplateApiController::class, 'update'])
                ->middleware('permission:credit-cards.manage')
                ->name('update');
            Route::post('/{template}/active', [SpendQualificationTemplateApiController::class, 'setActive'])
                ->middleware('permission:credit-cards.manage')
                ->name('active');
            Route::delete('/{template}', [SpendQualificationTemplateApiController::class, 'destroy'])
                ->middleware('permission:credit-cards.manage')
                ->name('destroy');
        });

    // === Quản trị "Hồ sơ thẻ" (22/11/2026) — gộp "Quản lý MCC" + "Lưu ý hồ sơ" ===
    // Trang danh sách/chi tiết; 2 trang cũ chuyển hướng về đây. Tài liệu nguồn: tải lên + thông tin.
    Route::get('/credit-card/profiles', [App\Http\Controllers\Admin\CreditCard\CardProfileAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.profiles.index');
    Route::get('/credit-card/profiles/{template}', [App\Http\Controllers\Admin\CreditCard\CardProfileAdminController::class, 'show'])
        ->whereNumber('template')
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.profiles.show');
    Route::post('/credit-card/profiles/{template}/documents', [App\Http\Controllers\Admin\CreditCard\CardProfileAdminController::class, 'storeDocument'])
        ->whereNumber('template')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.profiles.documents.store');
    Route::patch('/credit-card/profiles/{template}/documents/{document}', [App\Http\Controllers\Admin\CreditCard\CardProfileAdminController::class, 'updateDocument'])
        ->whereNumber('template')
        ->whereNumber('document')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.profiles.documents.update');
    Route::delete('/credit-card/profiles/{template}/documents/{document}', [App\Http\Controllers\Admin\CreditCard\CardProfileAdminController::class, 'destroyDocument'])
        ->whereNumber('template')
        ->whereNumber('document')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.profiles.documents.destroy');

    // === Quản trị "Quản lý MCC" (Credit Card) — HỒ SƠ MCC chính sách ===
    // Hồ sơ MCC admin nhập tay cho từng chính sách hệ thống (bảng included/excluded
    // + tài liệu ngân hàng đính kèm). Đọc dùng `credit-cards.view`, ghi dùng
    // `credit-cards.manage`. KHÔNG có route xoá hồ sơ (spec chỉ yêu cầu xem/sửa).
    // Thứ tự route: các đường TĨNH (`create`, `master`) đặt TRƯỚC `{profile}`;
    // `{profile}`/`{document}` ràng buộc SỐ để không nuốt các đường tĩnh.
    Route::get('/credit-card/mcc', [PolicyMccAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.mcc.index');
    Route::get('/credit-card/mcc/create', [PolicyMccAdminController::class, 'create'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc.create');
    Route::post('/credit-card/mcc', [PolicyMccAdminController::class, 'store'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc.store');
    Route::get('/credit-card/mcc/master', [PolicyMccAdminController::class, 'masterSearch'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.mcc.master');
    // Tài liệu ngân hàng: file nằm trên disk private, tải qua route kiểm tra quyền.
    Route::get('/credit-card/mcc/{profile}/documents/{document}', [PolicyMccAdminController::class, 'downloadDocument'])
        ->whereNumber('profile')
        ->whereNumber('document')
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.mcc.documents.download');
    Route::get('/credit-card/mcc/{profile}/edit', [PolicyMccAdminController::class, 'edit'])
        ->whereNumber('profile')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc.edit');
    Route::get('/credit-card/mcc/{profile}', [PolicyMccAdminController::class, 'show'])
        ->whereNumber('profile')
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.mcc.show');
    Route::patch('/credit-card/mcc/{profile}', [PolicyMccAdminController::class, 'update'])
        ->whereNumber('profile')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc.update');

    // === "Ánh xạ MCC → danh mục" của chính sách: quyết định danh mục giao dịch có MCC ===
    // Khối hiển thị nằm trong trang chính sách hoàn tiền; đây chỉ là các thao tác sửa (JSON).
    Route::post('/credit-card/mcc-category-maps', [PolicyMccCategoryMapAdminController::class, 'store'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc-category-maps.store');
    Route::post('/credit-card/mcc-category-maps/rebuild/{template}', [PolicyMccCategoryMapAdminController::class, 'rebuild'])
        ->whereNumber('template')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc-category-maps.rebuild');
    Route::put('/credit-card/mcc-category-maps/{template}/category/{category}', [PolicyMccCategoryMapAdminController::class, 'syncCategory'])
        ->whereNumber(['template', 'category'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc-category-maps.sync-category');
    Route::delete('/credit-card/mcc-category-maps/{map}', [PolicyMccCategoryMapAdminController::class, 'destroy'])
        ->whereNumber('map')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc-category-maps.destroy');

    // === "Mã MCC & danh mục": bảng mã MCC + danh mục mặc định (Gợi ý thẻ theo MCC) ===
    Route::get('/credit-card/mcc-codes', [MccCodeAdminController::class, 'index'])
        ->middleware('permission:credit-cards.view')
        ->name('credit-card.mcc-codes.index');
    Route::post('/credit-card/mcc-codes', [MccCodeAdminController::class, 'store'])
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc-codes.store');
    Route::patch('/credit-card/mcc-codes/{mccCode}', [MccCodeAdminController::class, 'update'])
        ->whereNumber('mccCode')
        ->middleware('permission:credit-cards.manage')
        ->name('credit-card.mcc-codes.update');

    // === "Merchant ↔ MCC": cửa hàng ↔ mã MCC + ghi chú (tra cứu hai chiều cho user) ===
    Route::prefix('/credit-card/mcc-merchants')->name('credit-card.mcc-merchants.')->group(function () {
        Route::get('/', [MccMerchantAdminController::class, 'index'])->middleware('permission:credit-cards.view')->name('index');
        Route::post('/', [MccMerchantAdminController::class, 'store'])->middleware('permission:credit-cards.manage')->name('store');
        Route::patch('/{mccMerchant}', [MccMerchantAdminController::class, 'update'])->whereNumber('mccMerchant')->middleware('permission:credit-cards.manage')->name('update');
        Route::delete('/{mccMerchant}', [MccMerchantAdminController::class, 'destroy'])->whereNumber('mccMerchant')->middleware('permission:credit-cards.manage')->name('destroy');
        Route::post('/{mccMerchant}/review', [MccMerchantAdminController::class, 'review'])->whereNumber('mccMerchant')->middleware('permission:credit-cards.manage')->name('review');
        Route::post('/{id}/restore', [MccMerchantAdminController::class, 'restore'])->whereNumber('id')->middleware('permission:credit-cards.manage')->name('restore');
    });

    // === "Đồng bộ dữ liệu RCGV": quét thủ công rcgv.vn → staging → áp MCC (chỉ thêm/bổ sung) ===
    Route::prefix('/credit-card/rcgv-sync')->name('credit-card.rcgv-sync.')->group(function () {
        Route::get('/', [RcgvSyncController::class, 'index'])->middleware('permission:credit-cards.view')->name('index');
        Route::post('/start', [RcgvSyncController::class, 'start'])->middleware('permission:credit-cards.manage')->name('start');
        Route::post('/stop', [RcgvSyncController::class, 'stop'])->middleware('permission:credit-cards.manage')->name('stop');
        Route::get('/status', [RcgvSyncController::class, 'status'])->middleware('permission:credit-cards.view')->name('status');
        Route::post('/rescan', [RcgvSyncController::class, 'rescan'])->middleware('permission:credit-cards.manage')->name('rescan');
        Route::post('/apply-mcc', [RcgvSyncController::class, 'applyMcc'])->middleware('permission:credit-cards.manage')->name('apply-mcc');
        Route::post('/ignore', [RcgvSyncController::class, 'ignore'])->middleware('permission:credit-cards.manage')->name('ignore');
        Route::post('/sync-merchants', [RcgvSyncController::class, 'syncMerchants'])->middleware('permission:credit-cards.manage')->name('sync-merchants');
        Route::get('/report', [RcgvSyncController::class, 'report'])->middleware('permission:credit-cards.view')->name('report');
    });
});

// Static pages - explicit routes
Route::get('/about', [StaticPageController::class, 'show'])
    ->defaults('slug', 'about')
    ->name('page.about');
Route::get('/contact', [StaticPageController::class, 'show'])
    ->defaults('slug', 'contact')
    ->name('page.contact');
Route::get('/faq', [StaticPageController::class, 'show'])
    ->defaults('slug', 'faq')
    ->name('page.faq');
Route::get('/privacy-policy', [StaticPageController::class, 'show'])
    ->defaults('slug', 'privacy-policy')
    ->name('page.privacy');
Route::get('/terms-of-service', [StaticPageController::class, 'show'])
    ->defaults('slug', 'terms-of-service')
    ->name('page.terms');
Route::get('/refund-policy', [StaticPageController::class, 'show'])
    ->defaults('slug', 'refund-policy')
    ->name('page.refund');
Route::get('/how-it-works', [StaticPageController::class, 'show'])
    ->defaults('slug', 'how-it-works')
    ->name('page.how_it_works');
Route::get('/cookie-policy', [StaticPageController::class, 'show'])
    ->defaults('slug', 'cookie-policy')
    ->name('page.cookie');

// Yêu cầu xóa dữ liệu Facebook/Instagram (công khai, theo yêu cầu Meta for Developers). Không cần đăng nhập.
Route::get('/data-deletion', [App\Http\Controllers\DataDeletionController::class, 'show'])->name('data-deletion.show');
Route::post('/data-deletion', [App\Http\Controllers\DataDeletionController::class, 'store'])
    ->middleware('throttle:5,10')->name('data-deletion.store');
Route::get('/data-deletion/verify/{reference}/{token}', [App\Http\Controllers\DataDeletionController::class, 'verify'])
    ->middleware('throttle:20,1')->name('data-deletion.verify');
Route::post('/data-deletion/status', [App\Http\Controllers\DataDeletionController::class, 'status'])
    ->middleware('throttle:10,1')->name('data-deletion.status');

// 301 redirects from old URLs
Route::redirect('/privacy', '/privacy-policy', 301);
Route::redirect('/terms', '/terms-of-service', 301);
Route::redirect('/refund', '/refund-policy', 301);
