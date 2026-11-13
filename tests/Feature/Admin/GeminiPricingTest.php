<?php

namespace Tests\Feature\Admin;

use App\Models\GeminiUsageLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\CreditCard\Ai\GeminiPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/** Bảng giá Gemini, hệ số tính phí khách và nhật ký chi phí từng lượt AI. */
class GeminiPricingTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $admin;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::findOrCreate('Admin');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    /** 1.000 token chữ + 2.000 ảnh + 3.000 âm thanh + 500 ra, giá mặc định, 26.000đ/USD. */
    private function usage(): array
    {
        return [
            'promptTokensDetails' => [
                ['modality' => 'TEXT', 'tokenCount' => 1000],
                ['modality' => 'IMAGE', 'tokenCount' => 2000],
                ['modality' => 'AUDIO', 'tokenCount' => 3000],
            ],
            'candidatesTokenCount' => 400,
            'thoughtsTokenCount' => 100,
        ];
    }

    #[Test]
    public function cost_is_computed_per_modality_with_exact_decimals_and_markup(): void
    {
        // USD = (1000×0,25 + 2000×0,25 + 3000×0,5 + 500×1,5) / 1e6 = 3000/1e6 = 0,003
        $c = app(GeminiPricing::class)->compute($this->usage(), 'image');

        $this->assertSame('0.00300000', $c['cost_usd']);
        $this->assertSame('78.0000', $c['cost_vnd']);      // 0,003 × 26.000
        $this->assertSame('85.8000', $c['charge_vnd']);    // × 1,1
        $this->assertSame(500, $c['output_tokens'], 'Token suy nghĩ tính như token ra.');
    }

    #[Test]
    public function changed_prices_and_markup_are_used_for_new_calls(): void
    {
        app(GeminiPricing::class)->save([
            'text_in' => '0.5', 'image_in' => '0.25', 'audio_in' => '0.5', 'output' => '1.5',
            'usd_vnd' => '25000', 'markup' => '2',
        ]);

        $c = app(GeminiPricing::class)->compute($this->usage(), 'image');

        $this->assertSame('0.00325000', $c['cost_usd']);   // chữ 1000 × 0,5 thay vì 0,25
        $this->assertSame('81.2500', $c['cost_vnd']);
        $this->assertSame('162.5000', $c['charge_vnd']);
    }

    #[Test]
    public function missing_modality_details_fall_back_to_the_input_kind(): void
    {
        $c = app(GeminiPricing::class)->compute(['promptTokenCount' => 1000, 'candidatesTokenCount' => 0], 'audio');

        $this->assertSame(1000, $c['audio_tokens']);
        $this->assertSame('0.00050000', $c['cost_usd']);
    }

    #[Test]
    public function an_ai_extraction_records_its_cost_snapshot(): void
    {
        config(['services.gemini.api_key' => 'k']);
        $user = User::factory()->create(['wallet_balance' => 10000]);
        $this->makeUserCard($user->id, ['name' => 'VP Cake']);
        $this->makeSystemCategory(['name' => 'Ăn uống']);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '2026-11-06|1000|VP Cake|Ăn uống']]]]],
            'usageMetadata' => $this->usage(),
        ])]);

        $this->actingAs($user)->postJson(
            route('credit-cards.api.transactions.ai-extract'),
            ['file' => UploadedFile::fake()->image('a.jpg')],
        )->assertOk();

        $log = GeminiUsageLog::query()->sole();
        $this->assertSame($user->id, (int) $log->user_id);
        $this->assertSame('image', $log->kind);
        $this->assertSame(1, (int) $log->rows_count);
        $this->assertSame('78.0000', number_format((float) $log->cost_vnd, 4, '.', ''));
        $this->assertSame('85.8000', number_format((float) $log->charge_vnd, 4, '.', ''));

        // Đổi bảng giá sau đó KHÔNG làm đổi dòng đã chốt.
        app(GeminiPricing::class)->save(['text_in' => '9', 'image_in' => '9', 'audio_in' => '9', 'output' => '9', 'usd_vnd' => '30000', 'markup' => '3']);
        $this->assertSame('85.8000', number_format((float) $log->fresh()->charge_vnd, 4, '.', ''));
    }

    #[Test]
    public function failed_upstream_calls_are_not_billed(): void
    {
        config(['services.gemini.api_key' => 'k']);
        $user = User::factory()->create(['wallet_balance' => 10000]);
        $this->makeUserCard($user->id);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 500)]);

        $this->actingAs($user)->postJson(
            route('credit-cards.api.transactions.ai-extract'),
            ['file' => UploadedFile::fake()->image('a.jpg')],
        )->assertStatus(502);

        $this->assertSame(0, GeminiUsageLog::query()->count());
    }

    #[Test]
    public function admin_can_view_and_update_pricing_including_comma_decimals(): void
    {
        $this->actingAs($this->admin)->get(route('admin.gemini-pricing.index'))
            ->assertOk()->assertSee('Chi phí AI');

        $this->actingAs($this->admin)->put(route('admin.gemini-pricing.update'), [
            'text_in' => '0,30', 'image_in' => '0.30', 'audio_in' => '0.60', 'output' => '1.8',
            'usd_vnd' => '25500', 'markup' => '1,15', 'daily_warn' => '800',
        ])->assertRedirect(route('admin.gemini-pricing.index'));

        $s = app(GeminiPricing::class)->settings();
        $this->assertSame('0.30', $s['text_in']);
        $this->assertSame('1.15', $s['markup']);
        $this->assertSame('25500', $s['usd_vnd']);
        $this->assertSame('800', $s['daily_warn']);
    }

    #[Test]
    public function invalid_pricing_input_is_rejected_and_nothing_is_saved(): void
    {
        $before = app(GeminiPricing::class)->settings();

        $this->actingAs($this->admin)->put(route('admin.gemini-pricing.update'), [
            'text_in' => '-1', 'image_in' => 'abc', 'audio_in' => '1e3', 'output' => '', 'usd_vnd' => '0', 'markup' => '101', 'daily_warn' => '-5',
        ])->assertSessionHasErrors(['text_in', 'image_in', 'audio_in', 'output', 'usd_vnd', 'markup', 'daily_warn']);

        $this->assertSame($before, app(GeminiPricing::class)->settings());
        $this->assertNull(Setting::query()->where('key', 'like', 'gemini_pricing.%')->first());
    }

    #[Test]
    public function non_admins_and_guests_cannot_reach_the_pricing_page(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get(route('admin.gemini-pricing.index'))->assertForbidden();
        $this->actingAs($member)->put(route('admin.gemini-pricing.update'), [])->assertForbidden();

        auth()->logout();
        $this->get(route('admin.gemini-pricing.index'))->assertRedirect();
    }

    #[Test]
    public function report_shows_totals_for_logged_calls(): void
    {
        GeminiUsageLog::create([
            'user_id' => $this->admin->id, 'kind' => 'audio', 'rows_count' => 2,
            'cost_usd' => '0.0001', 'usd_vnd' => '26000', 'markup' => '1.1',
            'cost_vnd' => '2.6000', 'charge_vnd' => '2.8600',
        ]);

        $this->actingAs($this->admin)->get(route('admin.gemini-pricing.index'))
            ->assertOk()->assertSee('Giọng nói')->assertSee('2,86đ');
    }
}
