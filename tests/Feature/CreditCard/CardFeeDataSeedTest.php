<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration nạp dữ liệu phí 19/11/2026: chỉ điền ô trống, khớp theo slug, ghi phí
 * riêng từng hạng cho hồ sơ dùng chung (VIB One/VIB Max), chạy lại không đổi gì.
 */
class CardFeeDataSeedTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_19_000006_seed_card_fee_data_2026_11_19.php';

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
    }

    private function template(string $slug): PolicyTemplate
    {
        return $this->makeSystemTemplate(['slug' => $slug, 'name' => $slug]);
    }

    private function profile(PolicyTemplate $template, array $attributes = []): PolicyMccProfile
    {
        return PolicyMccProfile::create(['policy_template_id' => $template->id, 'name' => $template->name.' hồ sơ'] + $attributes);
    }

    private function runSeed(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    #[Test]
    public function it_fills_empty_profile_fees_with_cycle_waiver_and_note(): void
    {
        $cake = $this->profile($this->template('cake-2in1-premium'));
        $mbPlatinum = $this->profile($this->template('mb-jcb-platinum'));
        $tiki = $this->profile($this->template('sacombank-tiki-platinum'));

        $this->runSeed();

        $cake->refresh();
        $this->assertSame('1200000.00', $cake->annual_fee_primary);
        $this->assertSame(3, (int) $cake->annual_fee_cycle_months);
        $this->assertStringContainsString('300.000đ mỗi 3 kỳ', $cake->annual_fee_note);

        $mbPlatinum->refresh();
        $this->assertSame('399000.00', $mbPlatinum->annual_fee_primary);
        $this->assertSame('50000000.00', $mbPlatinum->annual_spend_for_annual_fee_waiver);
        $this->assertSame(12, (int) $mbPlatinum->annual_fee_cycle_months);

        // Chỉ hoàn 20% ⇒ KHÔNG ghi mức miễn phí toàn bộ.
        $tiki->refresh();
        $this->assertSame('999000.00', $tiki->annual_fee_primary);
        $this->assertNull($tiki->annual_spend_for_annual_fee_waiver);
    }

    #[Test]
    public function it_never_overwrites_values_already_entered(): void
    {
        $acb = $this->profile($this->template('acb-visa-signature'), [
            'annual_fee_primary' => '2000000',
            'annual_spend_for_annual_fee_waiver' => '200000000',
        ]);

        $this->runSeed();
        $this->runSeed();

        $acb->refresh();
        $this->assertSame('2000000.00', $acb->annual_fee_primary);
        $this->assertSame('200000000.00', $acb->annual_spend_for_annual_fee_waiver);
    }

    #[Test]
    public function fx_and_lounge_seed_fills_empty_fields_and_appends_note(): void
    {
        $acb = $this->profile($this->template('acb-visa-signature'));
        DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->where('id', $acb->id)->update(['annual_fee_note' => 'Ghi chú cũ.']);
        $bvb = $this->profile($this->template('bvbank-jcb-ms'), ['annual_spend_for_annual_fee_waiver' => '99000000']);
        DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->where('id', $bvb->id)->update(['foreign_fee_percent' => '9.99']);

        $seed = fn () => (require base_path('database/migrations/creditcard/2026_11_19_000007_seed_card_fx_lounge_data_2026_11_19.php'))->up();
        $seed();
        $seed();

        $acb->refresh();
        $this->assertEquals(1.9, (float) $acb->foreign_fee_percent);
        $this->assertSame(4, (int) $acb->lounge_visits_per_year);
        $this->assertStringStartsWith('Ghi chú cũ. Phòng chờ Dragon Pass', $acb->annual_fee_note);
        $this->assertSame(1, substr_count($acb->annual_fee_note, 'Dragon Pass'));

        // Không ghi đè số đã có; ô trống (phòng chờ) vẫn được điền.
        $bvb->refresh();
        $this->assertEquals(9.99, (float) $bvb->foreign_fee_percent);
        $this->assertSame('99000000.00', $bvb->annual_spend_for_annual_fee_waiver);
        $this->assertSame(0, (int) $bvb->lounge_visits_per_year);
    }

    #[Test]
    public function welcome_online_transfer_seed_fills_empty_fields_only(): void
    {
        $hsbc = $this->profile($this->template('hsbc-cash-back'));
        $msb = $this->profile($this->template('msb-online-visa'));
        DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->where('id', $msb->id)
            ->update(['online_application' => false, 'welcome_offer' => 'Ưu đãi admin nhập']);

        $seed = fn () => (require base_path('database/migrations/creditcard/2026_11_19_000009_seed_card_welcome_online_transfer_data.php'))->up();
        $seed();
        $seed();

        $row = fn (int $id) => DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->find($id);

        $h = $row($hsbc->id);
        $this->assertSame(1, (int) $h->online_application);
        $this->assertNull($h->card_to_card_issuance); // không có công bố ⇒ vẫn chưa rõ
        $this->assertStringContainsString('2.000.000đ', $h->welcome_offer);
        $this->assertStringStartsWith('2026-12-31', (string) $h->welcome_offer_until);

        // Không ghi đè số admin đã nhập; ô trống vẫn được điền.
        $m = $row($msb->id);
        $this->assertSame(0, (int) $m->online_application);
        $this->assertSame('Ưu đãi admin nhập', $m->welcome_offer);
        $this->assertSame(1, (int) $m->card_to_card_issuance);
        $this->assertSame(1, substr_count((string) $m->annual_fee_note, 'hồ sơ tài chính thay thế'));
    }

    #[Test]
    public function shared_profiles_get_one_fee_row_per_card_tier(): void
    {
        $gold = $this->template('vib-one-card-visa-gold');
        $platinum = $this->template('vib-one-card-visa-platinum');
        $signature = $this->template('vib-one-card-visa-signature');
        $vibOne = $this->profile($gold);

        $starter = $this->template('vib-max-card-visa-starter');
        $elite = $this->template('vib-max-card-visa-elite');
        $vibMax = $this->profile($starter);

        $this->runSeed();
        $this->runSeed();

        $rows = DB::connection('creditcard')->table('credit_card_policy_mcc_profile_template_fees')->get();
        $this->assertCount(4, $rows); // 3 hạng VIB One + Elite (Plus/Pro không có mẫu trong test)

        $fee = fn (int $profileId, int $templateId) => $rows
            ->where('policy_mcc_profile_id', $profileId)->firstWhere('policy_template_id', $templateId);

        $this->assertSame(999000.0, (float) $fee($vibOne->id, $gold->id)->annual_fee);
        $this->assertSame(1999000.0, (float) $fee($vibOne->id, $platinum->id)->annual_fee);
        $this->assertSame(2999000.0, (float) $fee($vibOne->id, $signature->id)->annual_fee);

        $eliteFee = $fee($vibMax->id, $elite->id);
        $this->assertSame(4000000.0, (float) $eliteFee->annual_fee);
        $this->assertSame(3, (int) $eliteFee->annual_fee_cycle_months);

        // Phí chung của hồ sơ dùng chung không bị đụng tới.
        $this->assertNull($vibOne->refresh()->annual_fee_primary);
    }
}
