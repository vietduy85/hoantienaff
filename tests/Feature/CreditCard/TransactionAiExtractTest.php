<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Transaction;
use App\Models\User;
use App\Services\CreditCard\Ai\GeminiTransactionExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Nhập giao dịch bằng giọng nói / ảnh (Gemini). Gọi API luôn bị fake — không
 * test nào chạm Google thật.
 */
class TransactionAiExtractTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    private int $cardId;

    private int $categoryId;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.daily_limit' => 30,
        ]);

        $this->user = User::factory()->create();
        $card = $this->makeUserCard($this->user->id, ['name' => 'VP Cake']);
        $this->cardId = $card->id;
        $this->categoryId = $this->makeSystemCategory(['name' => 'Ăn uống'])->id;
    }

    private function fakeGemini(string $text, int $status = 200): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(
                $status === 200
                    ? ['candidates' => [['content' => ['parts' => [['text' => $text]]]]],
                        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20]]
                    : ['error' => ['message' => 'secret detail']],
                $status,
            ),
        ]);
    }

    private function send(?UploadedFile $file = null)
    {
        return $this->actingAs($this->user)->postJson(
            route('credit-cards.api.transactions.ai-extract'),
            $file === null ? [] : ['file' => $file],
        );
    }

    #[Test]
    public function an_audio_file_returns_draft_rows_mapped_to_the_users_card_and_category(): void
    {
        $this->fakeGemini("2026-11-06|300000|VP Cake|Ăn uống\n|45000|không rõ|Không rõ");

        $response = $this->send(UploadedFile::fake()->create('a.wav', 40, 'audio/wav'));

        $response->assertOk()
            ->assertJsonPath('data.0.amount', 300000)
            ->assertJsonPath('data.0.card_id', $this->cardId)
            ->assertJsonPath('data.0.category_id', $this->categoryId)
            ->assertJsonPath('data.1.card_id', null)
            ->assertJsonPath('data.1.category_id', null);

        Http::assertSent(fn ($r) => $r->hasHeader('x-goog-api-key', 'test-key')
            && ! str_contains($r->url(), 'test-key')
            && str_contains($r->url(), 'gemini-3.1-flash-lite')
            && str_contains((string) $r->body(), 'VP Cake'));
    }

    #[Test]
    public function extraction_never_writes_a_transaction(): void
    {
        $this->fakeGemini('2026-11-06|300000|VP Cake|Ăn uống');

        $this->send(UploadedFile::fake()->image('b.jpg'))->assertOk();

        $this->assertSame(0, Transaction::query()->count());
    }

    #[Test]
    public function malformed_zero_negative_and_bad_date_lines_are_handled_in_code(): void
    {
        $this->fakeGemini("không đúng định dạng\n2026-11-06|0|VP Cake|Ăn uống\n2026-11-06|-5000|VP Cake|Ăn uống\n2026-13-45|1.200.000|VP Cake|Ăn uống");

        $today = CarbonImmutable::now(config('app.timezone'))->toDateString();

        $this->send(UploadedFile::fake()->image('b.jpg'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', 1200000)
            ->assertJsonPath('data.0.date', $today)
            ->assertJsonCount(4, 'warnings');
    }

    #[Test]
    public function hallucinated_card_names_are_not_mapped(): void
    {
        $this->fakeGemini('2026-11-06|50000|Techcombank|Ăn uống');

        $this->send(UploadedFile::fake()->image('b.jpg'))
            ->assertOk()
            ->assertJsonPath('data.0.card_id', null);
    }

    #[Test]
    public function another_users_card_is_never_offered_to_the_model(): void
    {
        $other = User::factory()->create();
        $this->makeUserCard($other->id, ['name' => 'The Cua Nguoi Khac']);
        $this->fakeGemini('2026-11-06|50000|The Cua Nguoi Khac|Ăn uống');

        $this->send(UploadedFile::fake()->image('b.jpg'))
            ->assertOk()
            ->assertJsonPath('data.0.card_id', null);

        Http::assertSent(fn ($r) => ! str_contains((string) $r->body(), 'The Cua Nguoi Khac'));
    }

    #[Test]
    public function unsupported_or_missing_files_are_rejected_before_calling_the_api(): void
    {
        Http::fake();

        $this->send()->assertStatus(422);
        $this->send(UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'))->assertStatus(422);
        $this->send(UploadedFile::fake()->create('big.wav', 5000, 'audio/wav'))->assertStatus(422);

        Http::assertNothingSent();
    }

    #[Test]
    public function guests_cannot_use_it(): void
    {
        $this->postJson(route('credit-cards.api.transactions.ai-extract'))->assertUnauthorized();
    }

    #[Test]
    public function missing_api_key_returns_503_without_calling_google(): void
    {
        config(['services.gemini.api_key' => '']);
        Http::fake();

        $this->send(UploadedFile::fake()->image('b.jpg'))->assertStatus(503);

        Http::assertNothingSent();
    }

    #[Test]
    public function upstream_errors_give_a_safe_message_without_leaking_details(): void
    {
        $this->fakeGemini('', 500);

        $response = $this->send(UploadedFile::fake()->image('b.jpg'));

        $response->assertStatus(502);
        $this->assertStringNotContainsString('secret detail', $response->getContent());
        $this->assertStringNotContainsString('test-key', $response->getContent());
    }

    #[Test]
    public function daily_limit_blocks_further_calls(): void
    {
        config(['services.gemini.daily_limit' => 2]);
        Cache::flush();
        $this->fakeGemini('2026-11-06|1000|VP Cake|Ăn uống');

        $this->send(UploadedFile::fake()->image('b.jpg'))->assertOk();
        $this->send(UploadedFile::fake()->image('b.jpg'))->assertOk();
        $this->send(UploadedFile::fake()->image('b.jpg'))->assertStatus(429);

        Http::assertSentCount(2);
    }

    #[Test]
    public function user_without_a_usable_card_gets_422(): void
    {
        Http::fake();
        $lonely = User::factory()->create();

        $this->actingAs($lonely)->postJson(
            route('credit-cards.api.transactions.ai-extract'),
            ['file' => UploadedFile::fake()->image('b.jpg')],
        )->assertStatus(422);

        Http::assertNothingSent();
    }

    #[Test]
    public function prompt_contains_closed_lists_today_and_the_unknown_fallback(): void
    {
        $prompt = app(GeminiTransactionExtractor::class)->buildPrompt(
            'audio',
            CarbonImmutable::parse('2026-11-06'),
            ['VP Cake'],
            ['Ăn uống'],
        );

        $this->assertStringContainsString('2026-11-06', $prompt);
        $this->assertStringContainsString('VP Cake | Không rõ', $prompt);
        $this->assertStringContainsString('Ăn uống | Không rõ', $prompt);
        $this->assertStringContainsString('ngày|số tiền|thẻ|danh mục', $prompt);
    }

    #[Test]
    public function the_ai_box_sits_after_the_date_and_card_fields_so_they_can_be_chosen_first(): void
    {
        config(['services.gemini.api_key' => 'test-key']);

        $this->actingAs($this->user)->get(route('credit-cards.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'id="tx-transaction-date"',
                'id="tx-card"',
                'data-testid="ai-entry"',
                'id="tx-category"',
            ], false)
            ->assertSee('data-testid="ai-applied-note"', false);
    }

    // ---------------------------------------------------------------------
    // Cảnh báo phí AI trong ngày (> ngưỡng, mặc định 500đ)
    // ---------------------------------------------------------------------

    private function logCharge(int $userId, string $charge, ?string $at = null): void
    {
        $log = \App\Models\GeminiUsageLog::create([
            'user_id' => $userId, 'kind' => 'audio', 'rows_count' => 1,
            'cost_usd' => '0.0001', 'usd_vnd' => '26000', 'markup' => '1.1',
            'cost_vnd' => $charge, 'charge_vnd' => $charge,
        ]);

        if ($at !== null) {
            $log->forceFill(['created_at' => $at])->save();
        }
    }

    #[Test]
    public function today_charge_counts_only_this_user_and_only_today(): void
    {
        $daily = app(\App\Services\CreditCard\Ai\GeminiDailyUsage::class);
        $other = User::factory()->create();

        $this->logCharge($this->user->id, '300.0000');
        $this->logCharge($this->user->id, '250.5000');
        $this->logCharge($this->user->id, '999.0000', CarbonImmutable::now(config('app.timezone'))->subDay()->toDateTimeString());
        $this->logCharge($other->id, '999.0000');

        $this->assertSame('550.50', $daily->todayCharge($this->user->id));
        $this->assertSame(500, $daily->threshold());
    }

    #[Test]
    public function the_page_state_flags_usage_over_the_threshold_and_not_yet_acknowledged(): void
    {
        $daily = app(\App\Services\CreditCard\Ai\GeminiDailyUsage::class);

        $this->logCharge($this->user->id, '500.0000');
        $this->assertSame(['charge' => 500.0, 'threshold' => 500, 'acked' => false], $daily->state($this->user->id));

        $this->actingAs($this->user)->get(route('credit-cards.index'))
            ->assertOk()
            ->assertSee('data-testid="ai-cost-warning"', false)
            ->assertSee('ai_cost_ack_url', false);
    }

    #[Test]
    public function acknowledging_is_remembered_for_today_only_and_per_user(): void
    {
        $daily = app(\App\Services\CreditCard\Ai\GeminiDailyUsage::class);
        $other = User::factory()->create();

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.transactions.ai-cost-ack'))
            ->assertOk()->assertJson(['acknowledged' => true]);

        $this->assertTrue($daily->acknowledged($this->user->id));
        $this->assertFalse($daily->acknowledged($other->id));
        $this->assertFalse($daily->acknowledged($this->user->id, CarbonImmutable::now(config('app.timezone'))->addDay()));
    }

    #[Test]
    public function acknowledging_requires_login(): void
    {
        $this->postJson(route('credit-cards.api.transactions.ai-cost-ack'))->assertUnauthorized();
    }

    #[Test]
    public function an_extraction_returns_the_updated_daily_state(): void
    {
        $this->fakeGemini('2026-11-06|300000|VP Cake|Ăn uống');
        $this->logCharge($this->user->id, '600.0000');

        $this->send(UploadedFile::fake()->image('b.jpg'))
            ->assertOk()
            ->assertJsonPath('daily.threshold', 500)
            ->assertJsonPath('daily.acked', false)
            ->assertJsonPath('daily.charge', fn ($v) => $v >= 600);
    }

    #[Test]
    public function a_zero_threshold_turns_the_warning_off(): void
    {
        app(\App\Services\CreditCard\Ai\GeminiPricing::class)->save(['daily_warn' => '0']);

        $this->assertSame(0, app(\App\Services\CreditCard\Ai\GeminiDailyUsage::class)->threshold());
    }
}
