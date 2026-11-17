<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\CreditCardUserSetting;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CreditCardTransactionService;
use App\Services\CreditCard\StatementPeriodService;
use App\Support\CreditCard\CreditCardMoneyFormatter;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Trang Tổng quan — lớp TRÌNH BÀY (Phase 3).
 *
 * ---------------------------------------------------------------------------
 * BA BẤT BIẾN ĐƯỢC KHOÁ Ở ĐÂY
 * ---------------------------------------------------------------------------
 *   1. Thanh tiến độ CHỈ dùng số server đã tính, và Vạch-Min-Spend đọc thẳng từ
 *      policy RIÊNG của thẻ (`currentPolicy.min_total_spend`) chứ không đọc
 *      `calculation_meta` của kỳ. Cả ngưỡng Min lẫn mức chi tiêu mong muốn đều
 *      so trên `spent` — đúng số thanh đang đo và dòng "Chi tiêu" in ra — nên
 *      người dùng đối chiếu được bằng mắt: thanh chưa tới vạch đỏ thì CAM.
 *   2. Quota ĐỌC NGUYÊN VẸN output của Phase 2 (`CashbackQuotaService`), kể cả
 *      quy ước "không có trần riêng ⇒ bỏ phần `/ max` thay vì bịa số".
 *   3. Blade/JavaScript KHÔNG có công thức quota nào: vị trí vạch đỏ và bề rộng
 *      thanh đều lấy từ phần trăm server gửi xuống, không nhân/chia lại ở client.
 *
 * Các test ở đây kiểm tra HTML server-render. Việc bật/tắt ô "Hiển thị" là hành
 * vi Alpine phía client (project không có JS test runner), nên phần đó được khoá
 * bằng: mặc định bật đúng 3/3, và mỗi phần đúng một `x-show` trỏ tới khoá của
 * nó — tức cơ chế quyết định ẩn/hiện chứ không chỉ vẻ đẹp.
 */
class OverviewQuotaPresentationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
    }

    /**
     * KHÔNG để memo THOUSAND_VND rò sang test khác.
     *
     * Memo tĩnh theo `user_id` sống qua rollback của RefreshDatabase (id tái
     * sử dụng trong cùng process) — test có đổi đơn vị ở đây mà không flush
     * thì test kế render với đơn vị nghìn thay vì VND mặc định.
     */
    protected function tearDown(): void
    {
        CreditCardMoneyFormatter::flushAll();

        parent::tearDown();
    }

    // =====================================================================
    // §19.1–2 · Thanh tiến độ chỉ hiện khi có mục tiêu
    // =====================================================================

    #[Test]
    public function a_card_with_a_desired_spend_renders_a_progress_bar(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);

        $html = $this->overviewHtml();

        $this->assertStringContainsString('data-testid="card-progress-track"', $html);
        $this->assertStringContainsString('data-testid="card-progress-bar"', $html);
    }

    #[Test]
    public function a_card_without_a_desired_spend_renders_no_progress_bar_and_no_placeholder(): void
    {
        $this->makeUserCard($this->owner->id, ['desired_spend' => null]);

        $html = $this->overviewHtml();

        // KHÔNG suy diễn chiều dài thanh, và cũng không dựng ô "chưa đặt mục tiêu".
        $this->assertStringNotContainsString('data-testid="card-progress-track"', $html);
        $this->assertStringNotContainsString('data-testid="card-progress-bar"', $html);
    }

    // =====================================================================
    // §19.3–4 · Vạch đỏ của mức chi tiêu tối thiểu
    // =====================================================================

    #[Test]
    public function the_minimum_marker_comes_from_the_cards_own_policy(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $this->setCardMinimumSpend($card, '3000000');

        $this->makeOpenPeriod($card, ['total_eligible_spend' => '8000000.00']);

        $html = $this->overviewHtml();

        // v3: mức tối thiểu của policy thẻ là một dòng "Điều kiện của thẻ".
        $this->assertStringContainsString('Chi tiêu tối thiểu ≥ 3tr', $this->visibleTextOf($html));
        // Payload vẫn giữ tỉ lệ 3.000.000 / 15.000.000 = 20%.
        $this->assertSame('20.00', $this->metricsOf($html)[(string) $card->id]['minimum_percent']);
    }

    #[Test]
    public function no_minimum_marker_when_the_policy_has_no_minimum_threshold(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $this->setCardMinimumSpend($card, '0');

        $this->makeOpenPeriod($card, ['total_eligible_spend' => '8000000.00']);

        $html = $this->overviewHtml();

        // Thanh vẫn có (có mục tiêu), nhưng không vẽ vạch đỏ.
        $this->assertStringContainsString('data-testid="card-progress-track"', $html);
        $this->assertStringNotContainsString('data-testid="card-minimum-marker"', $html);

        // Không có vạch Min ⇒ không dùng Min để đổi màu: thanh xanh bình thường.
        $this->assertTrue($this->metricsOf($html)[(string) $card->id]['meets_minimum']);
    }

    #[Test]
    public function the_minimum_marker_survives_a_period_that_was_never_calculated(): void
    {
        // Vạch Min đọc policy của thẻ chứ không đọc `calculation_meta` của kỳ, nên
        // kỳ CHƯA BAO GIỜ được engine tính thì vẫn phải hiện vạch — cũng đúng lúc đó
        // `calculation_meta` còn rỗng, tức là mọi thứ Tổng quan đọc đều nằm trên thẻ.
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $this->setCardMinimumSpend($card, '3000000');

        $this->makeOpenPeriod($card, ['calculation_meta' => null]);

        $this->assertStringContainsString('Chi tiêu tối thiểu ≥ 3tr', $this->visibleTextOf($this->overviewHtml()));
    }

    #[Test]
    public function the_minimum_marker_never_borrows_the_engines_snapshot_threshold(): void
    {
        // Snapshot của kỳ vẫn còn ghi 4.000.000, nhưng policy RIÊNG của thẻ đã bị
        // sửa về 0. Tổng quan phải theo policy của thẻ (0 ⇒ không vạch, không đổi
        // màu) chứ không vẽ vạch theo snapshot cũ.
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $this->setCardMinimumSpend($card, '0');

        $this->makeOpenPeriod($card, [
            'total_eligible_spend' => '8000000.00',
            'calculation_meta' => ['min_total_spend' => 4000000.0],
        ]);

        $html = $this->overviewHtml();
        $metrics = $this->metricsOf($html)[(string) $card->id];

        $this->assertStringNotContainsString('data-testid="card-minimum-marker"', $html);
        $this->assertFalse($metrics['has_minimum']);
        $this->assertTrue($metrics['meets_minimum']);
    }

    // =====================================================================
    // §19.5–6 · Màu thanh theo Vạch-Min-Spend lưu trong policy của thẻ
    // =====================================================================

    #[Test]
    public function the_bar_is_amber_when_actual_spend_is_below_the_minimum(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();

        $this->setCardMinimumSpend($card, '3000000');
        $this->spend($card, $category, '2000000');

        $html = $this->overviewHtml();
        $metrics = $this->metricsOf($html)[(string) $card->id];

        $this->assertSame('2000000.00', $metrics['spent']);
        $this->assertFalse($metrics['meets_minimum']);
        // v3: dòng điều kiện báo thiếu (pill xanh dương) thay cho thanh cam.
        $this->assertStringContainsString('Chi tiêu tối thiểu ≥ 3tr Tổng chi kỳ này 2.000.000 đ Thiếu 1tr', $this->visibleTextOf($html));
    }

    #[Test]
    public function the_bar_is_green_once_actual_spend_reaches_the_minimum(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();

        $this->setCardMinimumSpend($card, '3000000');
        $this->spend($card, $category, '8000000');

        $html = $this->overviewHtml();
        $metrics = $this->metricsOf($html)[(string) $card->id];

        $this->assertTrue($metrics['meets_minimum']);
        $this->assertStringContainsString('Chi tiêu tối thiểu ≥ 3tr Tổng chi kỳ này 8.000.000 đ Đã đạt', $this->visibleTextOf($html));
    }

    #[Test]
    public function the_bar_colour_follows_the_spend_that_is_drawn_on_the_bar(): void
    {
        // 2.000.000đ chi trên thanh, Vạch-Min-Spend 3.000.000 ⇒ thanh CAM. Màu
        // phải đọc đúng số đang được vẽ, nếu đọ số khác (ví dụ số engine ghi) thì
        // thanh vẫn tụt quá vạch đỏ mà lại đổi màu — người dùng không tin được.
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();

        $this->setCardMinimumSpend($card, '3000000');
        $this->spend($card, $category, '2000000');

        $html = $this->overviewHtml();
        $metrics = $this->metricsOf($html)[(string) $card->id];

        $this->assertSame('2000000.00', $metrics['spent']);
        // 2.000.000 / 15.000.000 = 13.33% ⇒ thanh mới dừng ở đây, trước vạch đỏ.
        $this->assertSame('13.33', $metrics['progress_percent']);
        $this->assertSame('20.00', $metrics['minimum_percent']);
        $this->assertFalse($metrics['meets_minimum']);
    }

    // =====================================================================
    // §19.7 · Vượt mục tiêu không được tràn ngang
    // =====================================================================

    #[Test]
    public function overspending_never_widens_the_bar_past_the_track(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '10000000']);
        $category = $this->makeSystemCategory();

        $this->spend($card, $category, '25000000');

        $html = $this->overviewHtml();

        // Đạt 250% nhưng thanh kẹp 100% — không `width` nào vượt 100%; nhãn ghi đã đạt.
        $this->assertStringContainsString('✓ Đã đạt', $this->visibleTextOf($html));

        preg_match_all('/style="width: ([\d.]+)%"/', $html, $matches);
        $this->assertNotEmpty($matches[1], 'Không tìm thấy style width của thanh tiến độ.');

        $widths = array_map(static fn (string $w): float => (float) $w, $matches[1]);

        foreach ($widths as $width) {
            $this->assertLessThanOrEqual(100.0, $width, 'Thanh tiến độ bị kéo dài quá ô chứa.');
        }

        $this->assertContains(100.0, $widths, 'Vượt mục tiêu thì thanh phải đầy đúng 100%.');
    }

    #[Test]
    public function overspending_says_so_in_words(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '10000000']);
        $this->spend($card, $this->makeSystemCategory(), '25000000');

        $this->assertStringContainsString('✓ Đã đạt', $this->visibleTextOf($this->overviewHtml()));
    }

    // =====================================================================
    // §19.8–11 · Ba ô "Hiển thị"
    // =====================================================================

    #[Test]
    public function the_display_strip_offers_three_independent_options(): void
    {
        $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);

        $html = $this->overviewHtml();

        $this->assertStringContainsString('data-testid="overview-display-options"', $html);

        foreach (['toggle-spent' => 'display.spent', 'toggle-cb' => 'display.cb', 'toggle-quota' => 'display.quota'] as $testId => $model) {
            $this->assertMatchesRegularExpression(
                '/data-testid="'.$testId.'"/',
                $html,
                'Thiếu ô hiển thị '.$testId
            );
            $this->assertStringContainsString('x-model="'.$model.'"', $html);
        }
    }

    #[Test]
    public function every_display_option_is_on_by_default(): void
    {
        $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);

        $html = $this->overviewHtml();

        foreach (['toggle-spent', 'toggle-cb', 'toggle-quota', 'toggle-policy', 'toggle-stmt', 'toggle-time', 'toggle-tip'] as $testId) {
            $this->assertMatchesRegularExpression(
                '/data-testid="'.$testId.'"[^>]*\schecked/',
                $html,
                'Ô '.$testId.' phải mặc định BẬT'
            );
        }

        // Và phần tương ứng thực sự có trong HTML (không bị ẩn sẵn ở server).
        foreach (['card-spend-row', 'card-cashback-row'] as $testId) {
            $this->assertStringContainsString('data-testid="'.$testId.'"', $html);
        }
    }

    #[Test]
    public function each_display_option_governs_exactly_its_own_section(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null]],
            [['category_id' => $category->id, 'percent' => '5.000', 'quota' => true]]
        );

        $html = $this->overviewHtml();

        // Mỗi phần bị buộc bởi ĐÚNG khoá của nó — bỏ tick một ô không đụng phần
        // khác, nên ba lựa chọn thực sự độc lập chứ không phải ba cái chung.
        foreach (['spent' => 'card-spend-row', 'cb' => 'card-cashback-row', 'quota' => 'card-quota-section'] as $key => $testId) {
            $this->assertSame(
                1,
                preg_match('/<(\w+)[^>]*data-testid="'.$testId.'"[^>]*>/', $html, $tag),
                'Thiếu phần '.$testId
            );

            $this->assertStringContainsString(
                "x-show=\"showSection('".$key."')\"",
                $tag[0],
                'Phần '.$testId.' phải do khoá showSection(\''.$key.'\') điều khiển'
            );
        }

        // Cả ba khoá đều là khoá độc lập trong `display`.
        foreach (['spent', 'cb', 'quota'] as $key) {
            $this->assertStringContainsString($key.': ', $html);
        }
    }

    #[Test]
    public function the_display_choice_survives_a_page_change_via_local_storage(): void
    {
        $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);

        $html = $this->overviewHtml();

        // Không cần backend ⇒ không có cột DB, không có migration, không gọi API.
        $this->assertStringContainsString("ccDisplayStorageKey = 'cc-display-v3'", $html);
        $this->assertStringContainsString('window.localStorage.setItem(ccDisplayStorageKey', $html);
        $this->assertStringContainsString('window.localStorage.getItem(ccDisplayStorageKey)', $html);
        // Áp lại lựa chọn đã lưu khi component khởi tạo.
        $this->assertStringContainsString('ccReadStoredDisplay()', $html);
    }

    // =====================================================================
    // §19.12–13 · Bậc đích theo `desired_spend`
    // =====================================================================

    #[Test]
    public function the_cashback_ceiling_comes_from_the_tier_picked_by_desired_spend(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();

        $this->makePolicyForCard(
            $card,
            [
                ['name' => 'Bậc thấp', 'min' => 0, 'max' => 10000000, 'cap_period' => '100000.00'],
                ['name' => 'Bậc cao', 'min' => 10000000, 'max' => null, 'cap_period' => '900000.00'],
            ],
            [['category_id' => $category->id, 'percent' => '5.000']]
        );

        // Chi tiêu thực rất nhỏ — nếu chọn bậc theo chi tiêu thì ra "Bậc thấp".
        $period = $this->makeOpenPeriod($card, ['total_cashback' => '0.00']);
        $this->createTransaction($card, $category, '500000', $period);

        $html = $this->overviewHtml();

        // Bậc đích = bậc của `desired_spend` 15.000.000 ⇒ trần 900.000.
        $this->assertStringContainsString('900.000', $html);
        $this->assertStringNotContainsString('/ 100.000', $html);
    }

    #[Test]
    public function a_card_without_a_tier_ceiling_shows_no_denominator(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => null]],
            [['category_id' => $category->id, 'percent' => '5.000']]
        );

        $html = $this->overviewHtml();
        $metrics = $this->metricsOf($html)[(string) $card->id];

        $this->assertFalse($metrics['quota']['has_tier_cashback_max']);
        $this->assertNull($metrics['quota']['tier_cashback_max']);

        // Bậc không đặt trần ⇒ ô cashback chỉ còn số dự kiến, KHÔNG bịa "Trần X".
        $box = $this->visibleTextOf($this->blockOfTestId($html, 'card-cashback-row'));
        $this->assertStringContainsString('Cashback dự kiến', $box);
        $this->assertStringContainsString('Không giới hạn trần', $box);
        $this->assertStringNotContainsString('Trần ', $box);
    }

    // =====================================================================
    // §19.14–15 · Chỉ rule đã tick quota
    // =====================================================================

    #[Test]
    public function only_quota_categories_reach_the_overview(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null]],
            [
                ['category_id' => $shopee->id, 'percent' => '5.000', 'quota' => true],
                // Danh mục thường — KHÔNG tick quota ⇒ không hiện.
                ['category_id' => $food->id, 'percent' => '3.000', 'quota' => false],
            ]
        );

        $html = $this->overviewHtml();

        $this->assertStringContainsString('Shopee', $html);
        $this->assertStringNotContainsString('Ăn uống', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="card-quota-row"'));
    }

    #[Test]
    public function a_fallback_rule_never_reaches_the_overview(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null]],
            []
        );

        // Rule danh mục (tick quota) + rule fallback `scope_type = other`.
        $this->addRule($card, 0, [
            'scope_type' => PolicyTierCategory::SCOPE_CATEGORY,
            'category_id' => $shopee->id,
            'cashback_percent' => '5.000',
            'is_quota_category' => true,
        ]);
        $this->addRule($card, 0, [
            'scope_type' => PolicyTierCategory::SCOPE_OTHER,
            'category_id' => null,
            'cashback_percent' => '2.000',
        ]);

        $html = $this->overviewHtml();

        // Rule fallback không có danh mục cụ thể: không được sinh dòng quota,
        // cũng không hiện tỷ lệ 2% ở bất cứ đâu trên Tổng quan.
        $this->assertStringNotContainsString('2,00', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="card-quota-row"'));
    }

    // =====================================================================
    // §19.16–17 · Định dạng dòng quota
    // =====================================================================

    #[Test]
    public function a_capped_quota_category_shows_used_over_max_and_the_spend_estimate(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        // Trần riêng 300.000đ nhỏ hơn trần chung 500.000đ ⇒ cái nhỏ hơn thắng.
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000.00']],
            [['category_id' => $shopee->id, 'percent' => '5.000', 'cap_cat' => '300000.00', 'quota' => true]]
        );

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        $this->assertSame('0.00', $rule['cashback_used']);
        $this->assertSame('300000.00', $rule['cashback_max']);
        // 300.000đ hoàn / 5% ⇒ cần chi 6.000.000đ.
        $this->assertSame('6000000.00', $rule['spend_remaining_estimate']);

        $this->assertStringContainsString('Shopee', $html);
        $this->assertStringContainsString('300.000', $html);
        $this->assertStringContainsString('6.000.000', $html);
    }

    #[Test]
    public function an_uncapped_quota_category_never_shows_a_missing_max_as_a_number(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        // Không có trần riêng, nhưng bậc vẫn có trần chung 500.000đ.
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000.00']],
            [['category_id' => $shopee->id, 'percent' => '5.000', 'cap_cat' => null, 'quota' => true]]
        );

        $html = $this->overviewHtml();
        $metrics = $this->metricsOf($html)[(string) $card->id];
        $rule = $metrics['quota']['rules'][0];
        $row = $this->quotaRowOf($html);

        $this->assertNull($rule['cashback_max']);
        $this->assertFalse($rule['has_cashback_max']);

        // Vì không có trần riêng nên ngân sách chung vẫn còn hiệu lực: số tiền
        // chi thêm là CON SỐ chứ không phải null.
        $this->assertSame('500000.00', $rule['cashback_available_for_rule']);
        $this->assertSame('10000000.00', $rule['spend_remaining_estimate']);

        // Ô trống phải sạch: không "???", không chữ "null", và KHÔNG được bịa
        // trần riêng từ trần chung của bậc.
        // (Chỉ quét riêng dòng quota — payload Alpine chứa null ở nhiều chỗ vốn vậy.)
        $this->assertStringNotContainsString('???', $row);
        $this->assertStringNotContainsString('null', $row);

        // Trần chung KHÔNG BAO GIỜ được in theo kiểu trần riêng ("/ 500.000").
        $this->assertDoesNotMatchRegularExpression('/\/\s*500\.000/', $row, 'Trần chung không được in thành trần riêng.');

        // v3 (không trần riêng): `[đã dùng] · cần chi [x]` + "Không trần" — KHÔNG in
        // trần chung của bậc ra dòng quota như thể là hạn mức của danh mục.
        $this->assertStringNotContainsString('· còn', $row);
        $this->assertStringNotContainsString('500K', $row, 'Trần chung của bậc không được xuất hiện trên dòng quota.');
        $this->assertStringContainsString('0đ · cần chi 10tr', $this->visibleTextOf($row));
        $this->assertStringContainsString('Không trần', $this->visibleTextOf($row));

        // Toàn trang cũng không được còn dấu vết nhánh cũ.
        $this->assertStringNotContainsString('· còn', $html);
        $this->assertStringNotContainsString('card-quota-available', $html);
    }

    #[Test]
    public function a_quota_line_says_in_words_how_much_more_to_spend(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000.00']],
            [['category_id' => $shopee->id, 'percent' => '5.000', 'cap_cat' => '300000.00', 'quota' => true]]
        );

        $row = $this->quotaRowOf($this->overviewHtml());

        // "→ +2.000.000đ" là ký hiệu kỹ thuật, user không hiểu là phải chi bao
        // nhiêu. Dòng v3 nói thẳng "cần chi" + phần cashback còn nhận được.
        $text = $this->visibleTextOf($row);
        $this->assertStringContainsString('0đ / 300K · cần chi 6tr', $text);
        $this->assertStringContainsString('Còn 300K', $text);
        $this->assertStringNotContainsString('→ +', $row);

        // Cột tên co được (`min-width:0`) nên dòng không đẩy thẻ tràn ngang ở 390px.
        $this->assertStringContainsString('<span style="min-width:0">', $row);
    }

    #[Test]
    public function the_quota_section_sits_beside_the_cashback_section_not_inside_it(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null]],
            [['category_id' => $category->id, 'percent' => '5.000', 'quota' => true]]
        );

        $html = $this->overviewHtml();

        $cashbackAt = strpos($html, 'data-testid="card-cashback-row"');
        $quotaAt = strpos($html, 'data-testid="card-quota-section"');

        $this->assertIsInt($cashbackAt, 'Thiếu dòng cashback.');
        $this->assertIsInt($quotaAt, 'Thiếu phần quota.');

        // Thứ tự: tiền đã chi → cashback → quota.
        $this->assertLessThan($cashbackAt, strpos($html, 'data-testid="card-spend-row"'));
        $this->assertLessThan($quotaAt, $cashbackAt);

        // Ô cashback phải ĐÃ đóng trước khi ô quota mở ra. Nếu quota nằm bên
        // trong cashback thì bỏ tick "cashback" sẽ kéo mất quota ⇒ ba ô không
        // còn độc lập với nhau.
        $this->assertStringContainsString(
            '</div>',
            substr($html, $cashbackAt, $quotaAt - $cashbackAt),
            'Phần quota phải là anh em cùng cấp với dòng cashback, không lồng vào bên trong nó.'
        );
    }

    // =====================================================================
    // §19.18–19 · Combo và nhiều rule
    // =====================================================================

    #[Test]
    public function a_quota_combo_shows_the_combo_name(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $travel = $this->makeSystemCategory(['name' => 'Du lịch']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '1000000.00']],
            []
        );

        $combo = CategoryCombo::create([
            'scope' => 'system',
            'name' => 'Ăn chơi tháng này',
            'slug' => 'an-choi-thang-nay',
            'is_active' => true,
        ]);

        CategoryComboItem::create(['combo_id' => $combo->id, 'category_id' => $food->id, 'sort_order' => 0]);
        CategoryComboItem::create(['combo_id' => $combo->id, 'category_id' => $travel->id, 'sort_order' => 1]);

        $this->addRule($card, 0, [
            'scope_type' => PolicyTierCategory::SCOPE_CATEGORY,
            'category_id' => null,
            'combo_id' => $combo->id,
            'cashback_percent' => '5.000',
            'max_cashback_per_category_per_period' => '400000.00',
            'is_quota_category' => true,
        ]);

        $html = $this->overviewHtml();

        // Combo là MỘT đơn vị tính tiền ⇒ một dòng, tên combo, không phải tên
        // từng danh mục thành viên.
        $this->assertStringContainsString('Ăn chơi tháng này', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="card-quota-row"'));
        $this->assertStringNotContainsString('>Du lịch<', $html);

        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];
        $this->assertSame('Ăn chơi tháng này', $rule['combo_name']);
        $this->assertSame([$food->id, $travel->id], $rule['scope_category_ids']);
    }

    #[Test]
    public function several_quota_rules_each_get_one_compact_line(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $travel = $this->makeSystemCategory(['name' => 'Du lịch']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '1000000.00']],
            [
                ['category_id' => $shopee->id, 'percent' => '5.000', 'cap_cat' => '300000.00', 'quota' => true],
                ['category_id' => $food->id, 'percent' => '3.000', 'cap_cat' => '500000.00', 'quota' => true],
                ['category_id' => $travel->id, 'percent' => '2.000', 'cap_cat' => '200000.00', 'quota' => true],
            ]
        );

        $html = $this->overviewHtml();

        // Ba dòng, mỗi rule một dòng — không dựng ô vuông cho từng danh mục.
        $this->assertSame(3, substr_count($html, 'data-testid="card-quota-row"'));
        $this->assertSame(1, substr_count($html, 'data-testid="card-quota-section"'));
    }

    // =====================================================================
    // §19.20 · Không có rule quota thì không hiện mục rỗng
    // =====================================================================

    #[Test]
    public function a_card_with_no_quota_rule_shows_no_quota_heading_at_all(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null]],
            [['category_id' => $category->id, 'percent' => '5.000', 'quota' => false]]
        );

        $html = $this->overviewHtml();

        $this->assertStringNotContainsString('data-testid="card-quota-section"', $html);
        $this->assertStringNotContainsString('<p class="text-xs font-semibold text-gray-700 mb-0.5">Quota hoàn tiền</p>', $html);
    }

    #[Test]
    public function quota_is_a_faithful_mirror_of_the_cards_own_current_policy(): void
    {
        // REGRESSION — sự cố thật đã gặp trên dữ liệu thật.
        //
        // Người dùng tick ô quota trong TRÌNH SOẠN POLICY HỆ THỐNG (mẫu), nhưng
        // mỗi thẻ dùng bản SAO CHÉP riêng của nó. Bản sao được tạo ra ở một thời
        // điểm nào đó và không tự đồng bộ với mẫu, nên nếu tick mẫu SAU khi sao
        // chép thì bản sao vẫn còn 0 rule quota.
        //
        // Hai test này khoá lại CẢ HAI vế của hợp đồng:
        //  - vế có dữ liệu thì phải hiện  (`only_quota_categories_reach_the_overview`)
        //  - vế không có dữ liệu thì phải im, và KHÔNG được sinh tiêu đề rỗng.
        //
        // Nhờ vậy, lần sau gặp "quota không hiện" ta biết ngay tầng trình bày
        // vẫn đúng và phải đi kiểm tra policy của chính thẻ, chứ không mất công
        // sửa lại Blade.
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null]],
            [['category_id' => $category->id, 'percent' => '5.000', 'quota' => false]]
        );

        $html = $this->overviewHtml();

        // Policy ĐANG DÙNG của thẻ không có rule quota nào được tick.
        $this->assertSame([], $this->metricsOf($html)[(string) $card->id]['quota']['rules']);
        $this->assertStringNotContainsString('data-testid="card-quota-row"', $html);

        // Ô hiển thị "Quota hoàn tiền" vẫn còn BẬT (mặc định) — nghĩa là việc
        // không hiện KHÔNG phải do người dùng tắt, mà do đúng là không có dữ liệu.
        $this->assertMatchesRegularExpression(
            '/data-testid="toggle-quota"[^>]*\schecked/',
            $html
        );
    }

    // =====================================================================
    // §19.21 · Mobile: không tràn ngang (thẻ chi tiết v3)
    // =====================================================================

    #[Test]
    public function the_card_row_cannot_push_the_page_sideways(): void
    {
        $this->makeUserCard($this->owner->id, [
            'name' => 'Một cái tên thẻ rất dài để kiểm tra việc cắt chữ trên điện thoại',
            'desired_spend' => '15000000',
        ]);

        $html = $this->overviewHtml();

        // Cột tên co được trong flex (min-width:0) nên tên dài không đẩy thẻ tràn ngang.
        $this->assertStringContainsString('<div style="flex:1;min-width:0">', $html);
        // Thanh tiến độ nằm trong `.bar` (overflow:hidden trong CSS) nên vượt mục
        // tiêu cũng không thò ra ngoài ô chứa.
        $this->assertMatchesRegularExpression('/class="bar[^"]*"\s+data-testid="card-progress-track"/', $html);
        $this->assertStringContainsString('.cc-ui .bar { position: relative; height: 8px; background: var(--line-2); border-radius: 999px; overflow: hidden; }', file_get_contents(resource_path('css/credit-card-ui.css')));
        // Không có chiều rộng cố định kiểu Tailwind có thể tràn khung ở 390px.
        $this->assertDoesNotMatchRegularExpression('/\bw-\[\d+px\]/', $html);
        // Số tiền dùng chữ số đều (`num` = tabular-nums) để không nhảy khi làm mới.
        $this->assertStringContainsString('class="num"', $html);
    }

    #[Test]
    public function the_card_name_wraps_inside_a_shrinkable_column(): void
    {
        $this->makeUserCard($this->owner->id, [
            'name' => 'Một cái tên thẻ rất dài để kiểm tra việc cắt chữ trên điện thoại',
        ]);

        $html = $this->overviewHtml();

        // v3: tên thẻ xuống dòng (h3, `overflow-wrap:anywhere` trong CSS) trong cột co được.
        $this->assertMatchesRegularExpression('/<h3 data-testid="card-title">Một cái tên thẻ rất dài/', $html);
        $this->assertStringContainsString('overflow-wrap: anywhere', file_get_contents(resource_path('css/credit-card-ui.css')));
    }

    // =====================================================================
    // Header v3: ô màu theo ngân hàng + tên + nhãn số ngày
    // =====================================================================

    #[Test]
    public function each_card_header_shows_a_colour_chip_name_and_days_badge(): void
    {
        $this->makeUserCard($this->owner->id, ['name' => 'Thẻ một']);

        $html = $this->overviewHtml();

        preg_match('/<div class="ccard-head" data-testid="card-header">(.*?)<span class="pill/s', $html, $head);

        $this->assertNotEmpty($head, 'Thiếu header thẻ.');
        $this->assertMatchesRegularExpression('/class="chip-color" style="width:44px;height:30px;background:#[0-9A-Fa-f]{6}"/', $head[1]);
        $this->assertStringContainsString('data-testid="card-title"', $head[1]);
        $this->assertStringContainsString('data-testid="card-spending-days"', $html);
    }

    #[Test]
    public function cards_of_the_same_bank_share_a_colour_and_other_banks_differ(): void
    {
        $bankA = $this->makeBank(['name' => 'Ngân hàng A']);
        $bankB = $this->makeBank(['name' => 'Ngân hàng B']);

        $this->makeUserCard($this->owner->id, ['name' => 'A1', 'bank_id' => $bankA->id]);
        $this->makeUserCard($this->owner->id, ['name' => 'A2', 'bank_id' => $bankA->id]);
        $this->makeUserCard($this->owner->id, ['name' => 'B1', 'bank_id' => $bankB->id]);

        preg_match_all('/class="chip-color" style="width:44px;height:30px;background:(#[0-9A-Fa-f]{6})"/', $this->overviewHtml(), $colours);

        $this->assertCount(3, $colours[1]);
        $this->assertSame($colours[1][0], $colours[1][1], 'Cùng ngân hàng ⇒ cùng màu.');
        $this->assertNotSame($colours[1][0], $colours[1][2], 'Khác ngân hàng ⇒ khác màu.');
    }

    #[Test]
    public function the_card_footer_offers_detail_and_add_transaction(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['name' => 'Thẻ một']);

        $html = $this->overviewHtml();

        preg_match('/<div class="ccard-foot">(.*?)<\/div>/s', $html, $foot);

        $this->assertNotEmpty($foot, 'Thiếu chân thẻ.');
        $this->assertStringContainsString('data-testid="card-history-link"', $foot[1]);
        $this->assertStringContainsString('Xem chi tiết', $foot[1]);
        $this->assertStringContainsString('data-testid="card-add-transaction"', $foot[1]);
        $this->assertStringContainsString("openForm({$card->id})", $foot[1]);
    }

    // =====================================================================
    // §19.22 · Nút cũ vẫn chạy
    // =====================================================================

    #[Test]
    public function the_card_row_keeps_its_detail_link_to_the_cards_own_page(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['name' => 'Thẻ VCB chính']);

        $html = $this->overviewHtml();

        $this->assertStringContainsString('data-testid="card-history-link"', $html);
        $this->assertStringContainsString(route('credit-cards.transactions', ['userCard' => $card->id]), $html);
        $this->assertStringContainsString('Xem chi tiết', $html);
    }

    #[Test]
    public function the_overview_still_keeps_its_four_metric_tiles(): void
    {
        $this->makeUserCard($this->owner->id);

        $this->assertSame(4, substr_count($this->overviewHtml(), 'data-testid="stat-'));
    }

    // =====================================================================
    // Không tính lại ở tầng trình bày
    // =====================================================================

    #[Test]
    public function the_row_reprints_the_engine_numbers_and_recomputes_none_of_them(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '15000000']);
        $category = $this->makeSystemCategory();
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000.00']],
            [['category_id' => $category->id, 'percent' => '5.000', 'quota' => true]]
        );

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        // 500.000đ hoàn / 5% ⇒ 10.000.000đ chi thêm. Số này do Phase 2 tính;
        // Blade chỉ in lại đúng nó, chứ không tự chia lần nữa.
        $this->assertSame('10000000.00', $rule['spend_remaining_estimate']);
        $this->assertStringContainsString('cần chi 10tr', $this->visibleTextOf($this->quotaRowOf($html)));
    }

    // =====================================================================
    // Số tiền đã chi phải được trừ khỏi phòng hoàn tiền của bậc đích
    // =====================================================================

    #[Test]
    public function the_row_reports_the_room_left_after_the_cashback_the_spend_already_took(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '4000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        // Bậc 1 là bậc engine chạy với 3.655.000đ (0% ⇒ snapshot 0); bậc 2 là bậc
        // ĐÍCH theo mục tiêu 4.000.000đ: 10%, trần riêng 400.000đ.
        $this->makePolicyForCard(
            $card,
            [
                ['name' => 'Bậc 1', 'min' => 0, 'max' => 3999999, 'cap_period' => '1000000.00'],
                ['name' => 'Bậc 2', 'min' => 4000000, 'max' => null, 'cap_period' => '1000000.00'],
            ],
            [
                ['category_id' => $shopee->id, 'percent' => '0.000', 'only_tier' => 0],
                ['category_id' => $shopee->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true, 'only_tier' => 1],
            ]
        );

        $this->spend($card, $shopee, '3655000');

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        // `cashback_used` GIỮ NGUYÊN nghĩa snapshot: engine chạy bậc 1 @0% nên
        // chưa trả đồng nào. Số IN RA là cashback của số tiền đã chi ở tỷ lệ bậc
        // đích: 3.655.000 × 10% = 365.500đ.
        $this->assertSame('0.00', $rule['cashback_used']);
        $this->assertSame('365500.00', $rule['cashback_used_display']);
        $this->assertSame('365500.00', $rule['cashback_expected_from_spend']);
        $this->assertSame('400000.00', $rule['cashback_max']);
        $this->assertSame('34500.00', $rule['cashback_room_remaining']);

        // 34.500/10% = 345.000đ — KHÔNG phải 400.000/10% = 4.000.000đ.
        $this->assertSame('345000.00', $rule['spend_remaining_estimate']);

        $row = $this->visibleTextOf($this->quotaRowOf($html));

        // v3 (số gọn): đã dùng 365.500 → 366K, trần 400K, cần chi 345K, còn 34.500 → 35K.
        $this->assertStringContainsString('366K / 400K · cần chi 345K', $row);
        $this->assertStringContainsString('Còn 35K', $row);

        // KHÔNG in 0đ (cashback engine đã trả) và KHÔNG mời chi 4tr (400.000/10%).
        $this->assertStringNotContainsString('0đ / 400K', $row, 'Dòng quota không được mở đầu bằng 0đ.');
        $this->assertStringNotContainsString('4tr', $row);
    }

    #[Test]
    public function a_rule_with_no_cashback_room_left_says_the_quota_is_exhausted(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '4000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        $this->makePolicyForCard(
            $card,
            [
                ['name' => 'Bậc 1', 'min' => 0, 'max' => 3999999, 'cap_period' => '1000000.00'],
                ['name' => 'Bậc 2', 'min' => 4000000, 'max' => null, 'cap_period' => '1000000.00'],
            ],
            [
                ['category_id' => $shopee->id, 'percent' => '0.000', 'only_tier' => 0],
                ['category_id' => $shopee->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true, 'only_tier' => 1],
            ]
        );

        // 4.100.000 × 10% = 410.000đ > trần 400.000đ ⇒ không còn phòng.
        $this->spend($card, $shopee, '4100000');

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        $this->assertSame('0.00', $rule['cashback_room_remaining']);
        $this->assertSame('0.00', $rule['spend_remaining_estimate']);
        $this->assertTrue($rule['is_exhausted']);

        // Số in ra kẹp theo trần: không bao giờ "410.000 đ / 400.000 đ".
        $this->assertSame('400000.00', $rule['cashback_used_display']);

        $row = $this->visibleTextOf($this->quotaRowOf($html));

        $this->assertStringContainsString('400K / 400K · đã nhận đủ', $row);
        $this->assertStringContainsString('Hết quota', $row);
        $this->assertStringNotContainsString('cần chi', $row);
        $this->assertStringNotContainsString('410K', $row);
    }

    // =====================================================================
    // REGRESSION — hai sự cố thật trên dữ liệu thật (đã chốt xử lý)
    // =====================================================================

    #[Test]
    public function a_vpbank_shopee_quota_that_ate_past_its_cap_reads_fully_exhausted(): void
    {
        // Sự cố thật: Shopee tiêu 4.237.000 ⇒ cashback 423.700đ vượt trần riêng
        // 400.000đ. Dòng quota phải kẹp theo trần và nói HẾT QUOTA — không bao
        // giờ in "423.700 / 400.000", cũng không in "4.000.000" (trần stale) hay
        // nhánh "· còn".
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '5000000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        // Giống cấu hình thật: bậc KHÔNG đặt trần chung, trần nằm ở rule Shopee.
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null]],
            [['category_id' => $shopee->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true]]
        );

        $this->spend($card, $shopee, '4237000');

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        // Engine đã kẹp snapshot ở trần: 400.000đ, và trình bày cũng kẹp theo.
        $this->assertSame('400000.00', $rule['cashback_used']);
        $this->assertSame('400000.00', $rule['cashback_used_display']);
        $this->assertSame('400000.00', $rule['cashback_max']);
        $this->assertTrue($rule['is_exhausted']);

        $row = $this->visibleTextOf($this->quotaRowOf($html));

        // v3: `[trần] / [trần] · đã nhận đủ` + pill "Hết quota".
        $this->assertStringContainsString('400K / 400K · đã nhận đủ', $row);
        $this->assertStringContainsString('Hết quota', $row);
        $this->assertStringNotContainsString('424K', $row, 'Số vượt trần không được in ra.');
        $this->assertStringNotContainsString('4tr', $row);
        $this->assertStringNotContainsString('cần chi', $row);
        $this->assertStringNotContainsString('· còn', $html);
    }

    #[Test]
    public function an_msb_mdigi_quota_line_reads_used_over_cap_then_the_spend_estimate(): void
    {
        // Sự cố thật: dòng MSB Mdigi in nhánh "· còn 196.600 đ" (payload thiếu
        // trần riêng do policy stale). Sau chốt: format DUY NHẤT
        // `Tên: [đã dùng] / [trần] → Có thể chi thêm ~[x]`, ước lượng giữ nguyên.
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '1500000']);
        $food = $this->makeSystemCategory(['name' => 'Ẩm thực & Ăn uống']);

        // Giống cấu hình thật: trần chung của bậc VÀ trần riêng đều 300.000đ.
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '300000.00']],
            [['category_id' => $food->id, 'percent' => '20.000', 'cap_cat' => '300000.00', 'quota' => true]]
        );

        $this->spend($card, $food, '517000');

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        // 517.000 × 20% = 103.400đ; còn 196.600đ ⇒ 196.600 / 20% = 983.000đ.
        $this->assertSame('103400.00', $rule['cashback_used_display']);
        $this->assertSame('300000.00', $rule['cashback_max']);
        $this->assertSame('196600.00', $rule['cashback_available_for_rule']);
        $this->assertSame('983000.00', $rule['spend_remaining_estimate']);
        $this->assertFalse($rule['is_exhausted']);

        $row = $this->visibleTextOf($this->quotaRowByLabel($html, 'Ẩm thực & Ăn uống'));

        // v3: 103.400 → 103K / 300K · cần chi 983K; còn 196.600 → 197K.
        $this->assertStringContainsString('103K / 300K · cần chi 983K', $row);
        $this->assertStringContainsString('Còn 197K', $row);
        $this->assertStringNotContainsString('· còn', $row);
    }

    #[Test]
    public function a_stepup_quota_whose_snapshot_came_from_a_lower_tier_reads_the_target_tier_used(): void
    {
        // Sự cố thật (StepUp): engine chạy bậc 1 @6% nên ghi snapshot 300.000đ,
        // nhưng bậc ĐÍCH theo mục tiêu 10tr là bậc 2 @15%, trần riêng 700.000đ.
        // Dòng quota phải in số của BẬC ĐÍCH — 5.084.000 × 15% = 762.600 kẹp trần
        // riêng 700.000 — chứ KHÔNG lấy 300.000đ của bậc 1 lên mẫu số 700.000đ.
        $shopping = $this->makeSystemCategory(['name' => 'Mua sắm']);
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '10000000']);

        $this->makePolicyForCard(
            $card,
            [
                ['name' => 'Bậc 1', 'min' => 0, 'max' => 9999999, 'cap_period' => '400000.00'],
                ['name' => 'Bậc 2', 'min' => 10000000, 'max' => null, 'cap_period' => '900000.00'],
            ],
            [
                ['category_id' => $shopping->id, 'percent' => '6.000', 'cap_cat' => '300000.00', 'only_tier' => 0],
                ['category_id' => $shopping->id, 'percent' => '15.000', 'cap_cat' => '700000.00', 'quota' => true, 'only_tier' => 1],
            ]
        );

        $this->spend($card, $shopping, '5084000');

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        // Lịch sử là 300.000 của bậc 1; số IN RA là 700.000 của bậc đích.
        $this->assertSame('300000.00', $rule['cashback_used']);
        $this->assertSame('700000.00', $rule['cashback_used_display']);
        $this->assertSame('700000.00', $rule['cashback_max']);
        $this->assertTrue($rule['is_exhausted']);

        $row = $this->visibleTextOf($this->quotaRowByLabel($html, 'Mua sắm'));

        $this->assertStringContainsString('700K / 700K · đã nhận đủ', $row);
        $this->assertStringContainsString('Hết quota', $row);
        $this->assertStringNotContainsString('300K / 700K', $row);
        $this->assertStringNotContainsString('cần chi', $row);
    }

    #[Test]
    public function an_uncapped_rule_that_runs_out_of_tier_room_says_exhausted_with_no_denominator(): void
    {
        // Nhánh C khi hết phòng: `[đã dùng] · HẾT QUOTA` — nhất quán với nhánh B
        // (nói thẳng việc hết quota) nhưng KHÔNG bịa một "trần riêng" không tồn
        // tại để làm mẫu số.
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '3500000']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '300000.00']],
            [['category_id' => $shopee->id, 'percent' => '10.000', 'cap_cat' => null, 'quota' => true]]
        );

        // 3.500.000 × 10% = 350.000đ bị trần chung 300.000đ chặn ⇒ hết phòng.
        $this->spend($card, $shopee, '3500000');

        $html = $this->overviewHtml();
        $rule = $this->metricsOf($html)[(string) $card->id]['quota']['rules'][0];

        $this->assertNull($rule['cashback_max']);
        $this->assertTrue($rule['is_exhausted']);
        $this->assertSame('300000.00', $rule['cashback_used_display']);

        $row = $this->visibleTextOf($this->quotaRowByLabel($html, 'Shopee'));

        $this->assertStringContainsString('300K · đã nhận đủ', $row);
        $this->assertStringContainsString('Hết quota', $row);
        $this->assertStringNotContainsString('300K /', $row, 'Không có trần riêng thì không được có mẫu số.');
        $this->assertStringNotContainsString('· còn', $row);
        $this->assertStringNotContainsString('cần chi', $row);
    }

    #[Test]
    public function every_quota_line_shows_its_own_target_tier_rate_in_the_number_before_the_max(): void
    {
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '4000000']);

        // Bậc đích: Shopee 10%, Ăn uống 2% — KHÔNG dùng một rate chung cho cả bậc.
        $this->makePolicyForCard(
            $card,
            [
                ['name' => 'Bậc 1', 'min' => 0, 'max' => 3999999, 'cap_period' => '1000000.00'],
                ['name' => 'Bậc 2', 'min' => 4000000, 'max' => null, 'cap_period' => '1000000.00'],
            ],
            [
                ['category_id' => $shopee->id, 'percent' => '0.000', 'only_tier' => 0],
                ['category_id' => $food->id, 'percent' => '0.000', 'only_tier' => 0],
                ['category_id' => $shopee->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true, 'only_tier' => 1],
                ['category_id' => $food->id, 'percent' => '2.000', 'cap_cat' => '400000.00', 'quota' => true, 'only_tier' => 1],
            ]
        );

        $this->spend($card, $shopee, '3655000');
        $this->spend($card, $food, '1000000');

        $html = $this->overviewHtml();
        $rules = collect($this->metricsOf($html)[(string) $card->id]['quota']['rules'])
            ->keyBy('category_id');

        // Shopee 3.655.000 × 10% = 365.500; Ăn uống 1.000.000 × 2% = 20.000.
        $this->assertSame('365500.00', $rules[(int) $shopee->id]['cashback_used_display']);
        $this->assertSame('20000.00', $rules[(int) $food->id]['cashback_used_display']);

        $shopeeRow = $this->visibleTextOf($this->quotaRowByLabel($html, 'Shopee'));
        $foodRow = $this->visibleTextOf($this->quotaRowByLabel($html, 'Ăn uống'));

        $this->assertStringContainsString('366K / 400K', $shopeeRow);
        $this->assertStringContainsString('20K / 400K', $foodRow);

        // Mỗi dòng một rate riêng: 345.000 = 34.500/10%, 19.000.000 = 380.000/2%.
        $this->assertStringContainsString('cần chi 345K', $shopeeRow);
        $this->assertStringContainsString('cần chi 19tr', $foodRow);
    }

    // =====================================================================
    // Trần CHUNG của bậc hết TRƯỚC trần danh mục — "HẾT QUOTA" phải nói
    // đúng MỨC ĐÃ DÙNG của từng dòng, không in "trần/trần" vô nghĩa.
    // =====================================================================

    #[Test]
    public function every_quota_line_reads_exhausted_with_its_own_used_amount_when_the_tier_cap_is_gone(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '9000000']);
        $insurance = $this->makeSystemCategory(['name' => 'Bảo hiểm']);
        $health = $this->makeSystemCategory(['name' => 'Y tế']);
        $education = $this->makeSystemCategory(['name' => 'Giáo dục']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '800000.00']],
            [
                ['category_id' => $insurance->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true],
                ['category_id' => $health->id, 'percent' => '10.000', 'cap_cat' => '800000.00', 'quota' => true],
                ['category_id' => $education->id, 'percent' => '10.000', 'cap_cat' => '800000.00', 'quota' => true],
            ]
        );

        // 400.000 (Bảo hiểm, đúng trần riêng) + 400.000 (Y tế) = 800.000 —
        // trần CHUNG của bậc cạn đúng bằng cap_period, trước khi Y tế chạm
        // trần 800.000 riêng của nó.
        $this->spend($card, $insurance, '4000000');
        $this->spend($card, $health, '4000000');

        $html = $this->overviewHtml();
        $quota = $this->metricsOf($html)[(string) $card->id]['quota'];

        // Bậc hết thật: đã dùng 800.000 / 800.000 ⇒ còn 0.
        $this->assertSame('800000.00', $quota['tier_cashback_used']);
        $this->assertSame('0.00', $quota['tier_cashback_remaining']);
        $this->assertTrue($quota['is_exhausted']);

        foreach ($quota['rules'] as $rule) {
            $this->assertTrue(
                $rule['is_exhausted'],
                "Rule {$rule['category_name']} phải exhausted khi trần chung đã 0.",
            );
        }

        // Bảo hiểm: danh mục tự hết trước (400.000 = trần riêng 400.000).
        $insuranceRow = $this->visibleTextOf($this->quotaRowByLabel($html, 'Bảo hiểm'));
        $this->assertStringContainsString('400K / 400K · đã nhận đủ', $insuranceRow);

        // Y tế: trần RIÊNG vẫn còn 400.000 nhưng trần CHUNG đã hết — tử số
        // phải là mức đã dùng THẬT 400.000, KHÔNG phải "800K / 800K".
        $healthRow = $this->visibleTextOf($this->quotaRowByLabel($html, 'Y tế'));
        $this->assertStringContainsString('400K / 800K · đã nhận đủ', $healthRow);
        $this->assertStringNotContainsString('800K / 800K', $healthRow);

        // Giáo dục: chưa chi gì ⇒ 0/800K — vẫn là hết quota vì bậc hết.
        $educationRow = $this->visibleTextOf($this->quotaRowByLabel($html, 'Giáo dục'));
        $this->assertStringContainsString('0đ / 800K · đã nhận đủ', $educationRow);

        // Không dòng nào được mời "chi thêm" khi quỹ chung đã cạn.
        foreach ([$insuranceRow, $healthRow, $educationRow] as $row) {
            $this->assertStringContainsString('Hết quota', $row);
            $this->assertStringNotContainsString('cần chi', $row);
        }
    }

    #[Test]
    public function a_tier_with_room_left_keeps_the_estimate_while_a_capped_category_still_reads_exhausted(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '9000000']);
        $insurance = $this->makeSystemCategory(['name' => 'Bảo hiểm']);
        $health = $this->makeSystemCategory(['name' => 'Y tế']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '800000.00']],
            [
                ['category_id' => $insurance->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true],
                ['category_id' => $health->id, 'percent' => '10.000', 'cap_cat' => '800000.00', 'quota' => true],
            ]
        );

        // 400.000 + 100.000 = 500.000 ⇒ bậc còn 300.000.
        $this->spend($card, $insurance, '4000000');
        $this->spend($card, $health, '1000000');

        $html = $this->overviewHtml();
        $quota = $this->metricsOf($html)[(string) $card->id]['quota'];

        $this->assertSame('500000.00', $quota['tier_cashback_used']);
        $this->assertSame('300000.00', $quota['tier_cashback_remaining']);
        $this->assertFalse($quota['is_exhausted']);

        // Bảo hiểm: hết vì trần RIÊNG của chính nó (bachelor vẫn còn phòng).
        $insuranceRow = $this->visibleTextOf($this->quotaRowByLabel($html, 'Bảo hiểm'));
        $this->assertStringContainsString('400K / 400K · đã nhận đủ', $insuranceRow);
        $this->assertStringNotContainsString('cần chi', $insuranceRow);

        // Y tế: quỹ chung còn 300.000 ⇒ mời "chi thêm" 3.000.000 (300.000 / 10%),
        // KHÔNG bị nối gót Bảo hiểm thành "hết".
        $healthRule = collect($quota['rules'])->firstWhere('category_name', 'Y tế');
        $this->assertFalse($healthRule['is_exhausted']);

        $healthRow = $this->visibleTextOf($this->quotaRowByLabel($html, 'Y tế'));
        $this->assertStringContainsString('100K / 800K · cần chi 3tr', $healthRow);
        $this->assertStringNotContainsString('Hết quota', $healthRow);
    }

    // =====================================================================
    // Đơn vị nghìn: MỌI số Tổng quan là số NGUYÊN FLOOR, không thập phân,
    // không còn một đồng VND thô nào trong text người dùng thấy.
    // =====================================================================

    #[Test]
    public function thousand_unit_renders_every_overview_amount_as_a_floored_integer_without_raw_vnd(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '8000000']);
        $health = $this->makeSystemCategory(['name' => 'Y tế']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '800000.00']],
            [['category_id' => $health->id, 'percent' => '10.000', 'cap_cat' => '800000.00', 'quota' => true]],
        );

        // 4.569.990 × 10% = 456.999 đ cashback — số LẺ khắp nơi: chi tiêu,
        // cashback và quota đều phải floor về nhóm nghìn nguyên.
        $this->spend($card, $health, '4569990');

        $this->switchToThousandUnit();

        $html = $this->overviewHtml();

        // Tổng hạn mức 50.000.000 ⇒ 50.000; tổng chi tiêu 4.569.990 ⇒ 4.569
        // (KHÔNG phải 4.570 — floor, không làm tròn lên).
        $this->assertStringContainsString('<span>50.000&nbsp;<span>nghìn</span></span>', $html);
        $this->assertStringContainsString('<span>4.569&nbsp;<span>nghìn</span></span>', $html);

        // Dòng quota v3 dùng số gọn (K/tr) không phụ thuộc đơn vị: 456.999 ⇒ 457K,
        // ước lượng 3.430.010 ⇒ 3,43tr — không còn số VND thô/thập phân lẻ.
        $row = $this->visibleTextOf($this->quotaRowByLabel($html, 'Y tế'));
        $this->assertStringContainsString('457K / 800K · cần chi 3,43tr', $row);
        $this->assertStringNotContainsString('456.999', $row);
        $this->assertStringNotContainsString('3.430.010', $row);

        // Chốt cả trang: không còn bản hiển thị VND thô/thập phân nào.
        $visible = $this->visibleTextOf($html);
        $this->assertStringNotContainsString('4.569.990', $visible);
        $this->assertStringNotContainsString('4.569,990', $visible, 'Bản thập phân cũ của chi tiêu phải biến mất.');
        $this->assertStringNotContainsString('456,999', $visible, 'Bản thập phân cũ của quota phải biến mất.');
        $this->assertStringNotContainsString('3.430,010', $visible, 'Bản thập phân cũ của ước lượng phải biến mất.');
    }

    /** Đổi đơn vị qua endpoint — cùng cửa vào chính thức với người dùng bấm Lưu. */
    private function switchToThousandUnit(): void
    {
        $this->actingAs($this->owner)
            ->patchJson(route('credit-cards.api.settings.money-unit.update'), [
                'money_unit' => CreditCardUserSetting::MONEY_UNIT_THOUSAND,
            ])
            ->assertOk();

        CreditCardMoneyFormatter::flushAll();
    }

    /** Đổi sang nghìn + CHỦ ĐỘNG XOÁ ký tự — không hậu tố, chỉ còn con số. */
    private function switchToThousandUnitWithEmptySymbol(): void
    {
        $this->actingAs($this->owner)
            ->patchJson(route('credit-cards.api.settings.money-unit.update'), [
                'money_unit' => CreditCardUserSetting::MONEY_UNIT_THOUSAND,
                'money_unit_symbol' => '',
            ])
            ->assertOk();

        CreditCardMoneyFormatter::flushAll();
    }

    // =====================================================================
    // Engine CHƯA ghi snapshot (ineligible dưới min-spend) nhưng tiền đã chi
    // vẫn ăn tầng chung — lỗi LPBank: "Cashback dự kiến 800/800" mà các dòng
    // quota vẫn mời "Có thể chi thêm".
    // =====================================================================

    #[Test]
    public function an_unrun_engine_still_reads_exhausted_on_every_quota_line_with_the_true_numerators(): void
    {
        $this->makeLpbankStyleCard();

        // VND + đ — số thô phải khớp đúng trace: snapshot 0, dự kiến 856.382,50.
        $html = $this->overviewHtml();
        $cardId = (string) $this->firstCard()->id;
        $metrics = $this->metricsOf($html)[$cardId];
        $quota = $metrics['quota'];

        $this->assertSame('0.00', $quota['tier_cashback_used']);
        $this->assertSame('856382.50', $quota['tier_cashback_projected']);
        $this->assertSame('0.00', $quota['tier_cashback_remaining']);
        $this->assertTrue($quota['is_exhausted']);

        // "Cashback dự kiến" = 856.382,50 kẹp trần bậc ⇒ 800.000/800.000 — hai
        // dòng đầu và dòng quota PHẢI nói cùng một sự thật.
        $this->assertSame('800000.00', $metrics['expected_cashback']);

        // Hết quota thì phải là HẾT ở mọi dòng — không một dòng được mời chi thêm,
        // kể cả dòng có tử số lẻ (456.382,50 ⇒ 456K).
        $expected = [
            'Bảo hiểm' => '400K / 400K · đã nhận đủ',
            'Y tế' => '456K / 800K · đã nhận đủ',
            'Giáo dục' => '0đ / 800K · đã nhận đủ',
        ];

        foreach ($expected as $label => $text) {
            $row = $this->visibleTextOf($this->quotaRowByLabel($html, $label));
            $this->assertStringContainsString($text, $row);
            $this->assertStringContainsString('Hết quota', $row);
            $this->assertStringNotContainsString('cần chi', $row);
        }

        // Đổi sang nghìn: số gọn của v3 không đổi theo đơn vị, logic cũng không.
        $this->switchToThousandUnit();
        $html = $this->overviewHtml();

        foreach ($expected as $label => $text) {
            $row = $this->visibleTextOf($this->quotaRowByLabel($html, $label));
            $this->assertStringContainsString($text, $row);
            $this->assertStringNotContainsString('cần chi', $row);
        }
    }

    #[Test]
    public function a_single_unit_of_room_left_still_invites_one_unit_of_spend(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '8000000']);
        $health = $this->makeSystemCategory(['name' => 'Y tế']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '800000.00']],
            [['category_id' => $health->id, 'percent' => '10.000', 'cap_cat' => '800000.00', 'quota' => true]],
        );

        // 7.999.990 × 10% = 799.999đ — bậc còn đúng 1đ.
        $this->spend($card, $health, '7999990');

        $html = $this->overviewHtml();
        $quota = $this->metricsOf($html)[(string) $card->id]['quota'];

        $this->assertSame('1.00', $quota['tier_cashback_remaining']);
        $this->assertFalse($quota['is_exhausted']);

        // Số gọn làm tròn 799.999 thành "800K / 800K" — TRÔNG như đã đủ, nhưng 1đ vẫn
        // còn thật: logic KHÔNG được phán "hết" vì con số hiển thị.
        $row = $this->visibleTextOf($this->quotaRowByLabel($html, 'Y tế'));
        $this->assertStringContainsString('800K / 800K · cần chi 10đ', $row);
        $this->assertStringContainsString('Còn 1đ', $row);
        $this->assertStringNotContainsString('Hết quota', $row);

        $this->switchToThousandUnit();
        $row = $this->visibleTextOf($this->quotaRowByLabel($this->overviewHtml(), 'Y tế'));

        $this->assertStringContainsString('cần chi 10đ', $row);
        $this->assertStringNotContainsString('Hết quota', $row);
    }

    #[Test]
    public function quota_exhaustion_logic_is_identical_across_every_money_unit(): void
    {
        $this->makeLpbankStyleCard();

        $units = [
            [
                'label' => 'VND + đ',
                'switch' => null,
                'rows' => [
                    'Bảo hiểm' => '400K / 400K',
                    'Y tế' => '456K / 800K',
                    'Giáo dục' => '0đ / 800K',
                ],
            ],
            [
                // Dòng quota v3 dùng số gọn K/tr cho mọi đơn vị.
                'label' => 'nghìn + nghìn',
                'switch' => fn () => $this->switchToThousandUnit(),
                'rows' => [
                    'Bảo hiểm' => '400K / 400K',
                    'Y tế' => '456K / 800K',
                    'Giáo dục' => '0đ / 800K',
                ],
            ],
            [
                'label' => 'nghìn + ký tự rỗng',
                'switch' => fn () => $this->switchToThousandUnitWithEmptySymbol(),
                'rows' => [
                    'Bảo hiểm' => '400K / 400K',
                    'Y tế' => '456K / 800K',
                    'Giáo dục' => '0đ / 800K',
                ],
            ],
        ];

        foreach ($units as $unit) {
            if ($unit['switch'] !== null) {
                ($unit['switch'])();
            }

            $html = $this->overviewHtml();
            $quota = $this->metricsOf($html)[(string) $this->firstCard()->id]['quota'];

            // Số liệu THÔ không bao giờ đổi theo đơn vị hiển thị.
            $this->assertSame('0.00', $quota['tier_cashback_used'], $unit['label']);
            $this->assertSame('856382.50', $quota['tier_cashback_projected'], $unit['label']);
            $this->assertSame('0.00', $quota['tier_cashback_remaining'], $unit['label']);
            $this->assertTrue($quota['is_exhausted'], $unit['label']);

            // Cả ba dòng: hết quota, tử số đúng theo ĐƠN VỊ của lần lặp này.
            foreach ($unit['rows'] as $label => $numeratorOverMax) {
                $row = $this->visibleTextOf($this->quotaRowByLabel($html, $label));

                $this->assertStringContainsString($numeratorOverMax.' · đã nhận đủ', $row, "{$unit['label']} · {$label}");
                $this->assertStringContainsString('Hết quota', $row, "{$unit['label']} · {$label}");
                $this->assertStringNotContainsString('cần chi', $row, "{$unit['label']} · {$label}");
            }
        }
    }

    /**
     * Thẻ LPBank THẬT đã trace: mục tiêu 8tr ⇒ bậc đích "từ 8tr" trần 800.000đ,
     * `min_total_spend` của policy cũng 8tr nên engine chạy bậc dưới và ghi
     * snapshot = 0 cho mọi giao dịch (tổng 6.942.550 < 8tr).
     */
    private function makeLpbankStyleCard(): UserCard
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '8000000']);
        $insurance = $this->makeSystemCategory(['name' => 'Bảo hiểm']);
        $health = $this->makeSystemCategory(['name' => 'Y tế']);
        $education = $this->makeSystemCategory(['name' => 'Giáo dục']);

        $this->makePolicyForCard(
            $card,
            [
                ['name' => 'Bậc 1', 'min' => 0, 'max' => 7999999, 'cap_period' => '0.00'],
                ['name' => 'Bậc 2', 'min' => 8000000, 'max' => null, 'cap_period' => '800000.00'],
            ],
            [
                ['category_id' => $insurance->id, 'percent' => '15.000', 'cap_cat' => '400000.00', 'quota' => true, 'only_tier' => 1],
                ['category_id' => $health->id, 'percent' => '15.000', 'cap_cat' => '800000.00', 'quota' => true, 'only_tier' => 1],
                ['category_id' => $education->id, 'percent' => '15.000', 'cap_cat' => '800000.00', 'quota' => true, 'only_tier' => 1],
            ],
            ['min_total_spend' => '8000000'],
        );

        $this->spend($card, $insurance, '3900000');
        $this->spend($card, $health, '3042550');

        return $card->refresh();
    }

    // =====================================================================
    // Typography của dòng "Có thể chi thêm" trên mobile
    // =====================================================================

    #[Test]
    public function the_quota_line_amounts_use_the_designs_two_typographies(): void
    {
        $fixture = $this->overviewHtmlForTwoTierQuota(3655000.0);

        $row = $this->quotaRowByLabel($fixture, 'Shopee');

        // v3: dòng phụ (xám, `.s`) gồm đã dùng / trần · cần chi (đậm, màu cam); cột
        // phải (`.r`, xanh đậm) là cashback còn nhận được. Tên danh mục kèm tỉ lệ %.
        // Các span số mang thêm `x-text` để đổi ngay sau khi lưu giao dịch (không tải lại trang).
        $this->assertMatchesRegularExpression('/<span class="s"><span[^>]*>366K \/ 400K<\/span><span[^>]*> · <b class="need"[^>]*>cần chi 345K<\/b><\/span><\/span>/u', $row);
        $this->assertMatchesRegularExpression('/<span class="rate" data-testid="card-quota-rate">\d+(,\d+)?%<\/span>/u', $row);
        $this->assertMatchesRegularExpression('/<span class="r"[^>]*>Còn 35K<\/span>/u', $row);
    }

    #[Test]
    public function no_money_amount_on_a_quota_line_can_break_before_its_currency_suffix(): void
    {
        $fixture = $this->overviewHtmlForTwoTierQuota(3655000.0);
        $row = $this->visibleTextOf($this->quotaRowByLabel($fixture, 'Shopee'));

        // Số gọn ("366K", "345K") không có khoảng trắng giữa số và đơn vị nên không
        // thể tách dòng; cả dòng phụ và cột phải đều `white-space: nowrap`.
        foreach (['366K', '400K', '345K', '35K'] as $amount) {
            $this->assertStringContainsString($amount, $row);
        }

        $css = file_get_contents(resource_path('css/credit-card-ui.css'));
        $this->assertStringContainsString('.cc-ui .qrow .s { display: block; font-size: 12px; color: var(--muted-2); white-space: nowrap; }', $css);
        $this->assertStringContainsString('.cc-ui .qrow .r { justify-self: end; font-size: 13px; font-weight: 700; color: var(--money); white-space: nowrap; }', $css);
    }

    #[Test]
    public function a_long_estimate_still_keeps_its_amount_on_one_line(): void
    {
        // 3.000.000 × 10% = 300.000 ⇒ còn 100.000 hoàn tiền ⇒ cần chi 1.000.000đ.
        $fixture = $this->overviewHtmlForTwoTierQuota(3000000.0);
        $row = $this->visibleTextOf($this->quotaRowByLabel($fixture, 'Shopee'));

        $this->assertStringContainsString('300K / 400K · cần chi 1tr', $row);
        $this->assertStringContainsString('Còn 100K', $row);
    }

    #[Test]
    public function the_client_side_amounts_use_the_same_non_breaking_suffix(): void
    {
        $fixture = $this->overviewHtmlForTwoTierQuota(3655000.0);

        // `x-text` ghi đè nội dung phần tử, nên `&nbsp;` của bản render sẵn biến
        // mất sau khi Alpine chạy. Bản JS phải nối hậu tố bằng chính U+00A0 thì
        // "345.000" và "đ" mới không tách được ở cả hai thời điểm. Mọi chỗ nối
        // phải đi qua `ccMoneySuffixJoin()` — helper này chèn U+00A0 khi có hậu
        // tố (lấy từ `ccMoneySuffix()`) và bỏ hậu tố hẳn khi symbol rỗng.
        $this->assertMatchesRegularExpression(
            '/function ccMoneyVnd\(value\)\s*\{\s*return ccMoneySuffixJoin\(ccMoney\(value\)\);\s*\}/',
            $fixture,
        );
        $this->assertMatchesRegularExpression(
            '/function ccMoneySuffixJoin\(text\)\s*\{\s*const suffix = ccMoneySuffix\(\);\s*return suffix === \'\' \? String\(text\) : `\$\{text\}\\\\u00A0\$\{suffix\}`;/',
            $fixture,
        );

        // Và không chỗ nào được tự nối hậu tố bằng space thường nữa — đó là chỗ
        // ngắt dòng duy nhất, và nó nằm ở markup chứ không phải ở CSS.
        preg_match_all('/x-text="([^"]*)"/', $fixture, $matches);

        $this->assertNotEmpty($matches[1], 'Overview phải còn dùng x-text để cập nhật số liệu.');

        foreach ($matches[1] as $expression) {
            if (! str_contains($expression, 'ccMoney')) {
                continue;
            }

            $this->assertStringContainsString(
                'ccMoneyVnd(',
                $expression,
                "x-text=\"{$expression}\" phải dùng ccMoneyVnd để hậu tố không bị ngắt dòng.",
            );
            $this->assertStringNotContainsString(
                "' đ'",
                $expression,
                "x-text=\"{$expression}\" tự nối hậu tố bằng space thường — số và đ sẽ tách dòng.",
            );
        }
    }

    /**
     * Bóc markup đúng một phần tử có `data-testid`, kể cả khi thuộc tính nằm
     * trên dòng riêng.
     */
    private function markupOfTestId(string $html, string $testId): string
    {
        $position = strpos($html, 'data-testid="'.$testId.'"');

        $this->assertNotFalse($position, "Không tìm thấy data-testid={$testId}.");

        $open = strrpos(substr($html, 0, (int) $position), '<');
        $this->assertNotFalse($open);

        $close = strpos($html, '</span>', $position);
        $this->assertNotFalse($close);

        return substr($html, (int) $open, $close - (int) $open);
    }

    /**
     * Mọi thẻ `<span>` đang BỌC hậu tố "đ" trong một đoạn HTML.
     *
     * @return array<int, string> Thuộc tính `class` của từng thẻ, rỗng nếu không có.
     */
    private function moneySuffixSpansOf(string $html): array
    {
        preg_match_all('/<span([^>]*)>\s*đ\s*<\/span>/u', $html, $matches);

        return array_map(
            fn (string $attributes): string => preg_match('/class="([^"]*)"/', $attributes, $class) === 1 ? $class[1] : '',
            $matches[1] ?? [],
        );
    }

    /**
     * Fixture Card #8 cho các test trình bày: mục tiêu 4.000.000 ⇒ bậc đích bậc 2
     *
     * @10% với trần 400.000; engine chạy bậc 1 @0% nên snapshot bằng 0.
     */
    private function overviewHtmlForTwoTierQuota(float $spend): string
    {
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '4000000']);

        $this->makePolicyForCard(
            $card,
            [
                ['name' => 'Bậc 1', 'min' => 0, 'max' => 3999999, 'cap_period' => '1000000.00'],
                ['name' => 'Bậc 2', 'min' => 4000000, 'max' => null, 'cap_period' => '1000000.00'],
            ],
            [
                ['category_id' => $shopee->id, 'percent' => '0.000', 'only_tier' => 0],
                ['category_id' => $shopee->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true, 'only_tier' => 1],
            ]
        );

        $this->spend($card, $shopee, (string) (int) $spend);

        return $this->overviewHtml();
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function overviewHtml(): string
    {
        return $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();
    }

    private function firstCard(): UserCard
    {
        return UserCard::query()->where('user_id', $this->owner->id)->orderBy('id')->firstOrFail();
    }

    /**
     * Kỳ `open` chứa hôm nay, với các số engine đã ghi sẵn.
     *
     * `total_eligible_spend` + `calculation_meta.min_total_spend` là đúng hai số
     * engine dùng để quyết định có hoàn tiền hay không — test đặt thẳng để kiểm tra
     * lớp trình bày, không cần chạy lại engine.
     */
    private function makeOpenPeriod(UserCard $card, array $attributes = []): StatementPeriod
    {
        $today = CarbonImmutable::now();

        return $this->makeStatementPeriod($card, array_merge([
            'period_start' => $today->subDays(10)->toDateString(),
            'period_end' => $today->addDays(10)->toDateString(),
            'statement_date' => $today->addDays(10)->toDateString(),
            'payment_due_date' => $today->addDays(20)->toDateString(),
            'status' => StatementPeriod::STATUS_OPEN,
        ], $attributes));
    }

    /**
     * Ghi số liệu engine vào kỳ đang mở của thẻ.
     *
     * Engine thực sự lưu `total_eligible_spend` + `calculation_meta.min_total_spend`
     * vào bản ghi `StatementPeriod`; Tổng quan chỉ đọc lại hai số đó. Test đặt
     * thẳng để kiểm tra lớp trình bày mà không cần chạy lại engine.
     */
    private function writeEngineSnapshot(UserCard $card, array $attributes): StatementPeriod
    {
        $period = StatementPeriod::query()
            ->where('user_card_id', $card->id)
            ->orderByDesc('period_start')
            ->firstOrFail();

        $period->forceFill($attributes)->save();

        return $period->refresh();
    }

    private function createTransaction(UserCard $card, Category $category, string $amount, StatementPeriod $period): void
    {
        $this->spend($card, $category, $amount);

        // `spend()` để service tự sinh kỳ; test này cần kỳ có sẵn với số liệu
        // engine ghi sẵn nên gắn giao dịch vào kỳ đó.
        Transaction::query()
            ->where('user_card_id', $card->id)
            ->latest('id')
            ->firstOrFail()
            ->forceFill(['statement_period_id' => $period->id])
            ->save();
    }

    /**
     * Thêm rule thẳng vào một bậc.
     *
     * `makePolicyForCard()` chỉ nhận rule theo DANH MỤC (`category_id`), còn
     * combo và rule fallback cần `combo_id` / `scope_type` nên phải tự tạo —
     * đúng như trong `CashbackQuotaTest`.
     */
    private function addRule(UserCard $card, int $tierIndex, array $attributes): PolicyTierCategory
    {
        $tier = PolicyTier::query()
            ->where('policy_id', $card->current_policy_id)
            ->orderBy('sort_order')
            ->skip($tierIndex)
            ->firstOrFail();

        return PolicyTierCategory::create(array_merge([
            'tier_id' => $tier->id,
            'scope_type' => PolicyTierCategory::SCOPE_CATEGORY,
            'category_id' => null,
            'cashback_percent' => '5.000',
            'spend_from' => '0.00',
            'spend_to' => null,
            'is_enabled' => true,
            'counts_toward_tier_cap' => true,
            'is_quota_category' => false,
        ], $attributes));
    }

    /**
     * Gắn Vạch-Min-Spend vào policy RIÊNG của thẻ — đúng nơi Tổng quan phải đọc.
     *
     * Thẻ chưa có policy thì tạo một bản tối giản (chỉ cần `min_total_spend`);
     * thẻ đã có thì sửa đúng bản đó. Cố tình KHÔNG ghi vào System Policy và cũng
     * không ghi `calculation_meta` của kỳ: test phải chứng minh Tổng quan đọc nơi
     * này chứ không đọc hai chỗ kia.
     */
    private function setCardMinimumSpend(UserCard $card, string $minimum): UserCard
    {
        $policy = Policy::query()->find($card->current_policy_id);

        if ($policy === null) {
            $policy = Policy::create([
                'user_card_id' => $card->id,
                'version_no' => 1,
                'status' => Policy::STATUS_ACTIVE,
                'name' => 'Policy '.$card->name,
                'effective_from' => '2000-01-01',
                'effective_to' => null,
                'min_total_spend' => $minimum,
                'rounding_mode' => 'floor',
            ]);

            $policy->forceFill(['root_policy_id' => $policy->id])->save();

            $card->forceFill(['current_policy_id' => $policy->id])->save();
        } else {
            $policy->forceFill(['min_total_spend' => $minimum])->save();
        }

        return $card->refresh();
    }

    /**
     * Giao dịch đi qua service thật để chắc chắn nó được gắn kỳ + snapshot chính
     * sách — tạo bản ghi `Transaction` trần sẽ không có những thứ đó và số liệu
     * Tổng quan sẽ lệch.
     */
    private function spend(UserCard $card, Category $category, string $amount): void
    {
        [$start] = app(StatementPeriodService::class)->currentBoundaries($card, CarbonImmutable::now());

        $date = CarbonImmutable::now()->subDay();

        if ($date->lessThan($start)) {
            $date = $start;
        }

        app(CreditCardTransactionService::class)->create($card, [
            'transaction_date' => $date->toDateString(),
            'amount' => $amount,
            'category_id' => $category->id,
        ]);
    }

    /**
     * Bóc dòng quota mang NHÃN này.
     *
     * Thứ tự dòng trong HTML là thứ tự rule, nên test nhiều rule không được đoán
     * "dòng đầu là Shopee" — tìm theo nhãn mới đúng.
     */
    private function quotaRowByLabel(string $html, string $label): string
    {
        $offset = 0;

        while (true) {
            $position = strpos($html, 'data-testid="card-quota-row"', $offset);

            if ($position === false) {
                $this->fail("Không tìm thấy dòng quota nào mang nhãn {$label}.");
            }

            $end = strpos($html, '</li>', $position);
            $this->assertNotFalse($end, 'Dòng quota không đóng.');

            $row = substr($html, (int) $position, $end - (int) $position);
            $offset = $position + 1;

            if (str_contains($this->visibleTextOf($row), $label)) {
                return $row;
            }
        }
    }

    /**
     * CHỮ NGƯỜI DÙNG THẬT SỰ THẤY trong một đoạn HTML.
     *
     * Assert trên HTML thô sẽ bỏ sót đúng lỗi cần bắt: "345.000 đ đ" hay
     * "0 đ / 400.000 đ" đều là text node nằm xen giữa các thẻ `<span>`, nên
     * `assertStringContainsString` trên markup không bao giờ thấy chúng. Bóc thẻ
     * rồi gộp khoảng trắng lại là cách duy nhất kiểm tra được phần người đọc.
     *
     * `&nbsp;` bị đổi về space thường để kỳ vọng viết được như người đọc; hành vi
     * "không đứt dòng" của nó kiểm tra riêng bằng {@see moneyAmountNeverBreaks()}.
     */
    private function visibleTextOf(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Mọi mốc tiền phải là MỘT đơn vị: số và hậu tố "đ" nối bằng `&nbsp;`.
     *
     * Đây là thứ giữ "đ" không rơi xuống dòng riêng trên mobile. Chỉ kiểm tra text
     * đã bóc sẽ không bắt được: bóc xong space thường và `&nbsp;` giống nhau.
     *
     * @param  array<int, string>  $expectedAmounts  Chuỗi đã format, ví dụ `345.000`.
     */
    private function moneyAmountNeverBreaks(string $html, array $expectedAmounts): void
    {
        foreach ($expectedAmounts as $amount) {
            $this->assertStringContainsString(
                $amount.'&nbsp;',
                $html,
                "Số tiền {$amount} phải nối hậu tố bằng &nbsp; để không đứt dòng.",
            );
        }
    }

    /** Markup đầy đủ của phần tử mang testid, cân bằng thẻ lồng cùng tên. */
    private function blockOfTestId(string $html, string $testId): string
    {
        $position = strpos($html, 'data-testid="'.$testId.'"');
        $this->assertNotFalse($position, "Không tìm thấy data-testid={$testId}.");

        $start = (int) strrpos(substr($html, 0, (int) $position), '<');
        preg_match('/^<([a-z0-9]+)/i', substr($html, $start, 20), $m);
        $tag = $m[1];

        preg_match_all('#<(/?)'.$tag.'\b#i', $html, $marks, PREG_OFFSET_CAPTURE, $start);
        $depth = 0;

        foreach ($marks[0] as $i => $mark) {
            $depth += $marks[1][$i][0] === '/' ? -1 : 1;

            if ($depth === 0) {
                return substr($html, $start, $mark[1] - $start);
            }
        }

        $this->fail("Phần tử {$testId} không đóng.");
    }

    /** Bóc đúng markup của dòng quota thứ `$index` để soi một dòng, không soi cả trang. */
    private function quotaRowOf(string $html, int $index = 0): string
    {
        $position = false;
        $offset = 0;

        for ($i = 0; $i <= $index; $i++) {
            $position = strpos($html, 'data-testid="card-quota-row"', $offset);
            $this->assertNotFalse($position, 'Không tìm thấy dòng quota #'.$index.'.');
            $offset = $position + 1;
        }

        $end = strpos($html, '</li>', (int) $position);
        $this->assertNotFalse($end, 'Dòng quota không đóng.');

        return substr($html, (int) $position, $end - (int) $position);
    }

    /**
     * Bóc payload Alpine để đọc số liệu từng thẻ server đã gửi xuống.
     *
     * `@js()` escape hai lớp nên phải giải mã: string literal → JSON → mảng.
     *
     * @return array<string, array<string, mixed>>
     */
    private function metricsOf(string $html): array
    {
        $this->assertSame(
            1,
            preg_match("/x-data=\"creditCardOverview\(JSON\.parse\('(.*)'\)\)\"/", $html, $matches),
            'Không tìm thấy payload Alpine của trang Tổng quan.'
        );

        $json = json_decode('"'.$matches[1].'"', true);
        $decoded = json_decode($json, true);

        $this->assertIsArray($decoded);

        return $decoded['card_metrics'];
    }
}
