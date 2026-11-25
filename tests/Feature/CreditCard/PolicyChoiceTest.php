<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Danh mục tự chọn (22/11/2026): mẫu chứa rule cho mọi lựa chọn (lựa chọn không chọn = rule tắt),
 * form thẻ gửi `policy.choices` (+ `choice_from`), server bật/tắt rule và bổ sung rule còn thiếu.
 */
class PolicyChoiceTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_22_000006_seed_category_choices.php';

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        app(CreditCardSeeder::class)->run();
        $this->owner = User::factory()->create();
        CarbonImmutable::setTestNow('2026-11-10 09:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function migration_adds_disabled_option_rules_and_choice_config_once(): void
    {
        // Thẻ dùng Flex TRƯỚC khi mẫu có lựa chọn (chỉ có rule Ăn uống).
        $old = $this->flexCard();

        $this->migrate();
        $template = $this->template('vpbank-flex');
        $v2 = $template->defaultBlueprint();

        $this->assertSame(['an-uong', 'du-lich', 'mua-sam'], array_column($template->choice_config['options'], 'key'));
        $rules = $this->rulesOf($v2);
        $this->assertTrue($rules->firstWhere('category_id', $this->cat('am-thuc-an-uong'))->is_enabled);
        // "Chăm sóc sắc đẹp" chỉ có trên DB đang chạy ⇒ seeder test không có, migration bỏ qua.
        foreach (['ve-may-bay-du-lich', 'khach-san-luu-tru', 'thoi-trang'] as $slug) {
            $rule = $rules->firstWhere('category_id', $this->cat($slug));
            $this->assertFalse((bool) $rule->is_enabled, $slug);
            $this->assertSame('8.000', (string) $rule->cashback_percent);
        }

        // Mẫu trả lựa chọn mặc định; chạy lại không tạo version mới.
        $this->actingAs($this->owner)->getJson('/thetindung/api/mau-chinh-sach/'.$template->id)
            ->assertOk()->assertJsonPath('data.choice.picks', ['an-uong'])->assertJsonPath('data.choice.max', 1)
            // Form dùng bảng rule ⇒ lựa chọn để bật/tắt rule ngay khi đổi lựa chọn (trước khi lưu).
            ->assertJsonPath('data.choice.rule_options.'.$rules->firstWhere('category_id', $this->cat('am-thuc-an-uong'))->id, 'an-uong')
            ->assertJsonPath('data.choice.rule_options.'.$rules->firstWhere('category_id', $this->cat('khach-san-luu-tru'))->id, 'du-lich');
        $this->migrate();
        $this->assertSame($v2->id, $this->template('vpbank-flex')->defaultBlueprint()->id);

        // Thẻ cũ không đổi gì: vẫn Ăn uống 8% (từ 2 triệu/kỳ).
        $this->assertSame('240000.00', $this->cashback($old, 'am-thuc-an-uong', '3000000', '2026-11-05'));
    }

    #[Test]
    public function choosing_another_group_on_an_old_card_adds_its_rules_and_recalculates_the_open_period(): void
    {
        $card = $this->flexCard(); // clone trước migration ⇒ chưa có rule Du lịch
        $versionBefore = (int) $card->current_policy_id;
        $this->migrate();
        $this->addTxn($card, 'khach-san-luu-tru', '2000000', '2026-11-03');
        $this->addTxn($card, 'am-thuc-an-uong', '1000000', '2026-11-04');

        $this->actingAs($this->owner)->getJson("/thetindung/api/the/{$card->id}/chinh-sach/{$card->current_policy_id}")
            ->assertOk()->assertJsonPath('data.choice.picks', ['an-uong']);

        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), [
            'policy' => ['choices' => ['du-lich'], 'choice_from' => 'current'],
        ])->assertOk();

        $card->refresh();
        $this->assertSame($versionBefore, (int) $card->current_policy_id, 'Kỳ đang mở ⇒ sửa tại chỗ, không tạo version.');
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-11-05'));
        // Khách sạn 2tr × 8% = 160.000; Ăn uống đã tắt ⇒ 0.
        $this->assertSame('160000.00', (string) $period->refresh()->total_cashback);

        $this->actingAs($this->owner)->getJson("/thetindung/api/the/{$card->id}/chinh-sach/{$card->current_policy_id}")
            ->assertJsonPath('data.choice.picks', ['du-lich']);
    }

    #[Test]
    public function choosing_from_next_period_keeps_the_current_period_and_starts_a_new_version(): void
    {
        $this->migrate();
        $card = $this->flexCard();
        $before = (int) $card->current_policy_id;
        $this->addTxn($card, 'am-thuc-an-uong', '3000000', '2026-11-04');

        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), [
            'policy' => ['choices' => ['mua-sam'], 'choice_from' => 'next'],
        ])->assertOk();

        $card->refresh();
        $new = Policy::query()->findOrFail($card->current_policy_id);
        $this->assertNotSame($before, (int) $new->id);
        $next = app(StatementPeriodService::class)->currentPeriod($card)->period_end;
        $this->assertSame(CarbonImmutable::parse($next)->addDay()->toDateString(), $new->effective_from->toDateString());

        // Kỳ đang mở vẫn hoàn Ăn uống theo version cũ.
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-11-05'));
        app(CashbackRecordService::class)->calculatePeriod($card, $period);
        $this->assertSame('240000.00', (string) $period->refresh()->total_cashback);

        $enabled = $this->rulesOf($new)->where('is_enabled', true)->pluck('category_id')->filter()->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $this->assertSame([$this->cat('thoi-trang')], $enabled);
    }

    #[Test]
    public function combo_options_and_multi_pick_limits_follow_the_card_tier(): void
    {
        $this->migrate();
        $template = $this->template('vib-one-card-visa-platinum');
        $card = $this->makeUserCard($this->owner->id, ['name' => 'VIB One Card Platinum', 'bank_id' => $template->applicable_bank_id]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template, CarbonImmutable::parse('2026-11-01'));
        $card->refresh();

        // Mặc định Platinum: Mua sắm (combo riêng của user sau khi clone) + Bảo hiểm.
        $this->actingAs($this->owner)->getJson("/thetindung/api/the/{$card->id}/chinh-sach/{$card->current_policy_id}")
            ->assertJsonPath('data.choice.picks', ['mua-sam', 'bao-hiem'])->assertJsonPath('data.choice.max', 2);

        // Quá số lượng ⇒ 422, không đổi gì.
        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), [
            'policy' => ['choices' => ['mua-sam', 'du-lich', 'giao-duc']],
        ])->assertStatus(422);

        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), [
            'policy' => ['choices' => ['du-lich', 'giao-duc']],
        ])->assertOk();

        $rules = $this->rulesOf(Policy::query()->findOrFail($card->refresh()->current_policy_id));
        $this->assertFalse((bool) $rules->firstWhere('combo_id', '!=', null)->is_enabled, 'Combo Mua sắm tắt.');
        $this->assertFalse((bool) $rules->firstWhere('category_id', $this->cat('bao-hiem'))->is_enabled);
        foreach (['ve-may-bay-du-lich', 'khach-san-luu-tru', 'giao-duc-hoc-phi'] as $slug) {
            $this->assertTrue((bool) $rules->firstWhere('category_id', $this->cat($slug))->is_enabled, $slug);
        }
    }

    #[Test]
    public function market_suggestion_evaluates_every_option_and_says_which_group_to_pick(): void
    {
        $this->migrate();
        $template = $this->template('vpbank-flex');

        $rows = $this->actingAs($this->owner)->getJson(route('credit-cards.compare.recommend', [
            'amount' => 3000000, 'category_id' => $this->cat('khach-san-luu-tru'),
        ]))->assertOk()->json('data.market_cards') ?? [];
        $flex = collect($rows)->firstWhere('template_id', $template->id);

        // Mặc định Ăn uống không hoàn khách sạn; lựa chọn "Du lịch" hoàn 8%.
        $this->assertNotNull($flex, 'Flex phải xuất hiện nhờ lựa chọn Du lịch.');
        $this->assertSame('8.000', $flex['cashback_percent']);
        $this->assertStringContainsString('Du lịch', (string) $flex['choice_hint']);
    }

    #[Test]
    public function unknown_options_are_rejected(): void
    {
        $this->migrate();
        $card = $this->flexCard();

        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), [
            'policy' => ['choices' => ['the-thao']],
        ])->assertStatus(422);
    }

    #[Test]
    public function liobank_profile_migration_and_switching_to_the_cinema_group(): void
    {
        $template = $this->template('ocb-liobank');
        // MCC master của test trống ⇒ tạo vài mã với danh mục mặc định như DB thật.
        foreach (['5812' => 'am-thuc-an-uong', '5411' => 'sieu-thi-tien-loi', '4121' => 'goi-xe-di-chuyen', '4111' => 'goi-xe-di-chuyen', '7832' => null] as $mcc => $slug) {
            MccCode::query()->updateOrCreate(['mcc' => (string) $mcc], ['description_vi' => 'MCC '.$mcc, 'verification_status' => MccCode::STATUS_UNVERIFIED,
                'default_category_id' => $slug === null ? null : $this->cat($slug)]);
        }
        (require base_path('database/migrations/creditcard/2026_11_23_000001_seed_ocb_liobank_profile.php'))->up();
        $template->refresh();

        $db = DB::connection('creditcard');
        $this->assertSame('calendar_month', $template->cashback_cycle);
        $profile = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->first();
        $this->assertSame('2.99', (string) $profile->foreign_fee_percent);
        $this->assertNull($profile->annual_fee_primary, 'Miễn phí ⇒ NULL, ghi trong note.');
        $this->assertStringContainsString('THÁNG 11/2026', (string) $template->profile_todo);
        // Rạp chiếu phim (lựa chọn đang tắt) vẫn được ánh xạ; MCC di chuyển ngoài 4121 ⇒ Chi tiêu khác.
        $map = fn (string $mcc) => $db->table('credit_card_policy_mcc_category_maps')->where('policy_template_id', $template->id)
            ->where('mcc', $mcc)->where('is_primary', true)->value('category_id');
        $this->assertSame($this->cat('rap-chieu-phim'), (int) $map('7832'));
        $this->assertSame($this->cat('goi-xe-di-chuyen'), (int) $map('4121'));
        $this->assertSame($this->cat('chi-tieu-khac'), (int) $map('4111'));
        $this->assertSame($this->cat('sieu-thi-tien-loi'), (int) $map('5411'));

        // Thẻ chọn Rạp phim + Nhà hàng ⇒ rạp 3%, siêu thị về 0%.
        $card = $this->makeUserCard($this->owner->id, ['name' => 'Liobank', 'bank_id' => $template->applicable_bank_id]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template, CarbonImmutable::parse('2026-11-01'));
        $card->refresh();
        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), [
            'policy' => ['choices' => ['an-uong', 'rap-phim'], 'choice_from' => 'current'],
        ])->assertOk();

        $this->assertSame('30000.00', $this->cashback($card->refresh(), 'rap-chieu-phim', '1000000', '2026-11-05'));
        $this->assertSame('30000.00', $this->cashback($card, 'sieu-thi-tien-loi', '1000000', '2026-11-06'));
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function flexCard(): UserCard
    {
        $template = $this->template('vpbank-flex');
        $card = $this->makeUserCard($this->owner->id, ['name' => 'VPBank Flex', 'bank_id' => $template->applicable_bank_id]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template, CarbonImmutable::parse('2026-11-01'));

        return $card->refresh();
    }

    private function template(string $slug): PolicyTemplate
    {
        return PolicyTemplate::query()->system()->where('slug', $slug)->firstOrFail();
    }

    private function rulesOf(Policy $version)
    {
        return PolicyTierCategory::query()->whereIn('tier_id', DB::connection('creditcard')->table('credit_card_policy_tiers')->where('policy_id', $version->id)->pluck('id'))->get();
    }

    private function cat(string $slug): int
    {
        return (int) Category::query()->system()->where('slug', $slug)->value('id');
    }

    private function addTxn(UserCard $card, string $slug, string $amount, string $date): void
    {
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse($date));
        Transaction::create([
            'user_card_id' => $card->id, 'statement_period_id' => $period->id, 'category_id' => $this->cat($slug),
            'transaction_date' => $date, 'amount' => $amount, 'source' => Transaction::SOURCE_MANUAL,
        ]);
        app(CashbackRecordService::class)->calculatePeriod($card, $period);
    }

    private function cashback(UserCard $card, string $slug, string $amount, string $date): string
    {
        $this->addTxn($card, $slug, $amount, $date);

        return (string) app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse($date))->refresh()->total_cashback;
    }
}
