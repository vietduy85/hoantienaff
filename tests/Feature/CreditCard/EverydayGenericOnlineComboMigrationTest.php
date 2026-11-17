<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\User;
use App\Services\CreditCard\PolicyCloneService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration `2026_11_17_000002_everyday_generic_online_combo_and_min_tx_notice`.
 */
class EverydayGenericOnlineComboMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_17_000002_everyday_generic_online_combo_and_min_tx_notice.php';

    private CategoryCombo $evo;

    private CategoryCombo $online;

    private PolicyTemplate $everyday;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(CreditCardSeeder::class)->run();

        $this->evo = CategoryCombo::query()->system()->where('slug', 'tpb-evo-online')->firstOrFail();
        $this->online = CategoryCombo::query()->system()->where('slug', 'combo-mua-sam-truc-tuyen')->firstOrFail();
        $this->everyday = PolicyTemplate::query()->system()->where('slug', 'techcombank-everyday')->firstOrFail();

        // Dựng lại trạng thái DB live trước khi sửa: Everyday trỏ combo TPBank EVO, chưa có "Lưu ý".
        $this->everydayRules()->where('combo_id', $this->online->id)->update(['combo_id' => $this->evo->id]);
        $this->everyday->forceFill(['user_notice' => '• Không hoàn tiền: Cờ bạc.'])->save();
    }

    #[Test]
    public function everyday_rules_point_to_the_generic_online_combo(): void
    {
        $evoTemplateRules = $this->rulesOfTemplate('tpb-evo')->where('combo_id', $this->evo->id)->count();
        $this->assertGreaterThan(0, $evoTemplateRules);

        $this->migrate();

        $this->assertSame(0, $this->everydayRules()->where('combo_id', $this->evo->id)->count());
        $this->assertSame(3, $this->everydayRules()->where('combo_id', $this->online->id)->count());
        // Min 200.000đ giữ nguyên.
        $this->assertSame(3, $this->everydayRules()->where('combo_id', $this->online->id)->where('min_transaction_amount', 200000)->count());
        // TPBank EVO vẫn dùng combo của chính nó.
        $this->assertSame($evoTemplateRules, $this->rulesOfTemplate('tpb-evo')->where('combo_id', $this->evo->id)->count());
    }

    #[Test]
    public function card_clone_of_the_tpbank_combo_is_renamed(): void
    {
        $user = User::factory()->create();
        $card = $this->makeUserCard($user->id, ['name' => 'Techcombank Everyday']);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $this->everyday, CarbonImmutable::parse('2026-11-01'));

        $comboIds = PolicyTierCategory::query()
            ->whereHas('tier.policyVersion', fn ($q) => $q->where('user_card_id', $card->id))
            ->whereNotNull('combo_id')
            ->pluck('combo_id')
            ->unique();
        $this->assertCount(1, $comboIds);

        $this->migrate();

        $this->assertSame('Combo Mua sắm trực tuyến (từ thẻ)', CategoryCombo::query()->findOrFail($comboIds->first())->name);
    }

    #[Test]
    public function notice_mentions_minimum_transaction_once(): void
    {
        $this->migrate();
        $this->migrate();

        $notice = (string) $this->everyday->refresh()->user_notice;

        $this->assertSame(1, substr_count($notice, 'Chỉ hoàn tiền cho giao dịch từ 200.000đ'));
        $this->assertStringContainsString('Combo Mua sắm trực tuyến', $notice);
        $this->assertStringContainsString('• Không hoàn tiền: Cờ bạc.', $notice);
    }

    #[Test]
    public function card_policy_form_shows_the_minimum_transaction_field(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('credit-cards.manage'))
            ->assertOk()
            ->assertSee('Giao dịch tối thiểu')
            ->assertSee('rule.min_transaction_amount', false)
            ->assertSee('chỉ GD từ', false);
    }

    private function everydayRules()
    {
        return $this->rulesOfTemplate('techcombank-everyday');
    }

    private function rulesOfTemplate(string $slug)
    {
        $template = PolicyTemplate::query()->system()->where('slug', $slug)->firstOrFail();

        return PolicyTierCategory::query()
            ->whereHas('tier.policyVersion', fn ($q) => $q->where('template_id', $template->id)->whereNull('user_card_id'));
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }
}
