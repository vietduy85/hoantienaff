<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CashCategory;
use App\Models\CreditCard\CashEntry;
use App\Models\User;
use App\Services\CreditCard\Ai\GeminiTransactionExtractor;
use App\Services\CreditCard\CreditCardUserSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Sổ thu chi: nhập bằng giọng nói / ảnh (Gemini) và giao diện đồng bộ với Tổng quan.
 * Gọi API luôn bị fake — không test nào chạm Google thật.
 */
class CashBookAiTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    private int $food;

    private int $salary;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        config(['services.gemini.api_key' => 'test-key', 'services.gemini.daily_limit' => 30]);

        $this->user = User::factory()->create(['wallet_balance' => 10000]);
        app(CreditCardUserSettingService::class)->updateCashBookEnabled($this->user->id, true);
        $this->food = (int) CashCategory::query()->where('slug', 'an-uong')->value('id');
        $this->salary = (int) CashCategory::query()->where('slug', 'luong')->value('id');
    }

    private function fakeGemini(string $text): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(
                ['candidates' => [['content' => ['parts' => [['text' => $text]]]]],
                    'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20]],
                200,
            ),
        ]);
    }

    private function send(string $kind = 'audio', ?User $user = null)
    {
        $file = $kind === 'audio'
            ? UploadedFile::fake()->create('a.wav', 20, 'audio/wav')
            : UploadedFile::fake()->image('a.jpg');

        return $this->actingAs($user ?? $this->user)->postJson(route('credit-cards.api.cash-book.ai-extract'), ['file' => $file]);
    }

    private function extractor(): GeminiTransactionExtractor
    {
        return app(GeminiTransactionExtractor::class);
    }

    #[Test]
    public function several_images_are_read_together_in_one_call(): void
    {
        $this->fakeGemini("2026-11-05|50000|chi|Ăn uống|Quán A\n2026-11-01|15000000|thu|Lương|Công ty");

        $this->actingAs($this->user)->postJson(route('credit-cards.api.cash-book.ai-extract'), [
            'files' => [UploadedFile::fake()->image('1.jpg'), UploadedFile::fake()->image('2.jpg')],
        ])->assertOk()->assertJsonCount(2, 'data');

        Http::assertSentCount(1);
        Http::assertSent(fn ($r): bool => count($r['contents'][0]['parts']) === 3
            && str_contains($r['contents'][0]['parts'][0]['text'], 'Có 2 ảnh'));
    }

    #[Test]
    public function parse_maps_type_and_picks_the_category_from_the_matching_kind_only(): void
    {
        $r = $this->extractor()->parseCash(
            "2026-11-05|50000|chi|Ăn uống|Quán A\n2026-11-01|15000000|thu|Lương|Công ty\n2026-11-02|1000|thu|Ăn uống|x",
            CarbonImmutable::parse('2026-11-09'),
            [$this->food => 'Ăn uống'],
            [$this->salary => 'Lương'],
        );

        $this->assertSame('expense', $r['rows'][0]['type']);
        $this->assertSame($this->food, $r['rows'][0]['category_id']);
        $this->assertSame('Quán A', $r['rows'][0]['merchant']);
        $this->assertSame('income', $r['rows'][1]['type']);
        $this->assertSame($this->salary, $r['rows'][1]['category_id']);
        $this->assertNull($r['rows'][2]['category_id'], 'Danh mục chi không được gán cho khoản thu.');
    }

    #[Test]
    public function parse_leaves_unknown_type_null_and_drops_bad_amounts_and_dates(): void
    {
        $r = $this->extractor()->parseCash(
            "2026-11-05|50000|không rõ|Ăn uống\n2026-11-05|-5|chi|Ăn uống\nabc|1000|chi|Ăn uống\n|2000|chi|Không rõ\nđọc không ra",
            CarbonImmutable::parse('2026-11-09'),
            [$this->food => 'Ăn uống'],
            [],
        );

        $this->assertCount(3, $r['rows']);
        $this->assertNull($r['rows'][0]['type']);
        $this->assertNull($r['rows'][0]['category_id']);
        $this->assertSame('2026-11-09', $r['rows'][1]['date'], 'Ngày hỏng ⇒ hôm nay.');
        $this->assertSame('2026-11-09', $r['rows'][2]['date'], 'Ngày rỗng ⇒ hôm nay.');
        $this->assertNull($r['rows'][2]['category_id']);
        $this->assertNotEmpty($r['warnings']);
    }

    #[Test]
    public function the_prompt_lists_both_category_kinds_the_unknown_fallback_and_has_no_card_column(): void
    {
        $prompt = $this->extractor()->buildCashPrompt('image', CarbonImmutable::parse('2026-11-09'), ['Ăn uống'], ['Lương']);

        $this->assertStringContainsString('2026-11-09', $prompt);
        $this->assertStringContainsString('Ăn uống | Không rõ', $prompt);
        $this->assertStringContainsString('Lương | Không rõ', $prompt);
        $this->assertStringContainsString('ngày|số tiền|loại|danh mục|nơi chi hoặc nguồn thu', $prompt);
        $this->assertStringNotContainsString('Thẻ chọn', $prompt);
    }

    #[Test]
    public function the_endpoint_returns_draft_rows_and_writes_nothing(): void
    {
        $this->fakeGemini("2026-11-05|50000|chi|Ăn uống|Quán A\n2026-11-01|15000000|thu|Lương|");

        $before = CashEntry::query()->count();

        $this->send('audio')->assertOk()
            ->assertJsonPath('data.0.type', 'expense')
            ->assertJsonPath('data.0.category_id', $this->food)
            ->assertJsonPath('data.1.type', 'income')
            ->assertJsonPath('data.1.category_id', $this->salary)
            ->assertJsonStructure(['daily' => ['charge', 'threshold', 'acked']]);

        $this->assertSame($before, CashEntry::query()->count());
    }

    #[Test]
    public function it_works_for_images_and_requires_the_cash_book_to_be_enabled(): void
    {
        $this->fakeGemini('2026-11-05|50000|chi|Ăn uống|Quán A');
        $this->send('image')->assertOk()->assertJsonPath('data.0.merchant', 'Quán A');

        $off = User::factory()->create();
        Http::fake();
        $this->send('audio', $off)->assertStatus(403);
        Http::assertNothingSent();
    }

    #[Test]
    public function guests_and_a_missing_key_are_rejected_without_calling_google(): void
    {
        Http::fake();

        $this->postJson(route('credit-cards.api.cash-book.ai-extract'), [])->assertStatus(401);

        config(['services.gemini.api_key' => '']);
        $this->send('audio')->assertStatus(503);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_daily_limit_is_shared_with_card_entry(): void
    {
        $this->fakeGemini('2026-11-05|50000|chi|Ăn uống');
        config(['services.gemini.daily_limit' => 1]);

        $this->send('audio')->assertOk();
        $this->send('audio')->assertStatus(429);
    }

    #[Test]
    public function the_page_matches_the_overview_layout_and_offers_type_amount_and_ai_without_a_card(): void
    {
        $html = $this->actingAs($this->user)->get(route('credit-cards.cash-book'))->assertOk()->getContent();

        foreach (['class="page-head"', 'class="kpis"', 'data-testid="cash-hero"', 'fab', 'data-testid="cash-form"',
            'data-testid="cash-type-expense"', 'data-testid="cash-type-income"', 'data-testid="ai-voice-button"',
            'data-testid="ai-image-input"', 'data-testid="ai-review"', 'data-testid="ai-cost-warning"', 'cb-category-income'] as $needle) {
            $this->assertStringContainsString($needle, $html, "Thiếu: {$needle}");
        }

        $this->assertStringNotContainsString('name="user_card_id"', $html);
        $this->assertStringNotContainsString('Thẻ tín dụng</label>', $html, 'Form thu chi không có ô chọn thẻ.');
        $this->assertStringContainsString('Ghi thu chi ngoài thẻ (tiền mặt, chuyển khoản)', $html);
    }

    #[Test]
    public function the_ai_box_is_hidden_without_a_key(): void
    {
        config(['services.gemini.api_key' => '']);

        $html = $this->actingAs($this->user)->get(route('credit-cards.cash-book'))->assertOk()->getContent();

        $this->assertStringContainsString('aiEnabled: !! state.ai_enabled', $html);
        // @js() có thể mã hóa dấu nháy ("), nên khớp theo "ai_enabled" + ký tự phân cách + false.
        $this->assertMatchesRegularExpression('/ai_enabled.{1,12}false/', $html);
    }

    #[Test]
    public function the_sidebar_add_button_opens_the_cash_form_not_the_card_form(): void
    {
        $html = $this->actingAs($this->user)->get(route('credit-cards.cash-book'))->assertOk()->getContent();

        $this->assertStringContainsString(route('credit-cards.cash-book', ['nhap' => 1]), $html);
        $this->assertStringContainsString("@click.prevent=\"\$dispatch('cc-open-transaction')\"", $html);
    }
}
