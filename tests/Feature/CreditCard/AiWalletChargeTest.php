<?php

namespace Tests\Feature\CreditCard;

use App\Models\GeminiUsageLog;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\CreditCard\Ai\GeminiUsageRecorder;
use App\Services\CreditCard\Ai\GeminiWeeklySettlement;
use App\Services\CreditCard\CreditCardUserSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Phí AI trừ ví NGAY sau mỗi lượt (thay cho quyết toán theo tuần). Đường ghi tiền nên kiểm:
 * số tiền + làm tròn, lịch sử ví, chặn khi ví không đủ, không trừ trùng với quyết toán tuần.
 */
class AiWalletChargeTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        config(['services.gemini.api_key' => 'test-key', 'services.gemini.daily_limit' => 30, 'services.gemini.min_balance_per_file' => 30]);
    }

    private function userWith(float $balance): User
    {
        $user = User::factory()->create(['username' => 'u'.uniqid()]);
        $user->forceFill(['wallet_balance' => $balance])->save();
        $this->makeUserCard($user->id, ['name' => 'VP Cake']);
        $this->makeSystemCategory(['name' => 'Ăn uống']);

        return $user;
    }

    private function fakeGemini(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '2026-11-12|300000|VP Cake|Ăn uống']]]]],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 50],
        ])]);
    }

    #[Test]
    public function each_ai_call_is_debited_right_away_with_a_wallet_history_row(): void
    {
        $user = $this->userWith(1000);
        $this->fakeGemini();

        $this->actingAs($user)->postJson(route('credit-cards.api.transactions.ai-extract'), [
            'file' => UploadedFile::fake()->create('a.wav', 20, 'audio/wav'),
        ])->assertOk();

        $log = GeminiUsageLog::query()->sole();
        $amount = GeminiUsageRecorder::walletAmount((string) $log->charge_vnd);
        $tx = WalletTransaction::query()->sole();

        $this->assertSame((int) $tx->id, (int) $log->wallet_transaction_id);
        $this->assertSame('gemini_usage_log', $tx->reference_type);
        $this->assertSame((int) $log->id, (int) $tx->reference_id);
        $this->assertSame(WalletTransaction::DIRECTION_DEBIT, $tx->direction);
        $this->assertSame($amount.'.00', number_format((float) $tx->amount, 2, '.', ''));
        $this->assertStringContainsString('nhập giao dịch thẻ', $tx->description);
        $this->assertStringContainsString('giọng nói', $tx->description);
        $this->assertSame(GeminiUsageRecorder::FEATURE_CARD, $log->feature);
        $this->assertEqualsWithDelta(1000 - (float) $amount, (float) $user->fresh()->wallet_balance, 0.001);

        // Quyết toán tuần không thu lại lượt đã trừ.
        $result = app(GeminiWeeklySettlement::class)->run(CarbonImmutable::now()->addWeeks(2));
        $this->assertSame(0, $result['settled']);
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    #[Test]
    public function cash_book_calls_are_labelled_as_such(): void
    {
        $user = $this->userWith(1000);
        app(CreditCardUserSettingService::class)->updateCashBookEnabled($user->id, true);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '2026-11-12|50000|chi|Ăn uống|Quán A']]]]],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 50],
        ])]);

        $this->actingAs($user)->postJson(route('credit-cards.api.cash-book.ai-extract'), [
            'file' => UploadedFile::fake()->image('a.jpg'),
        ])->assertOk();

        $this->assertStringContainsString('Sổ thu chi', WalletTransaction::query()->sole()->description);
        $this->assertSame(GeminiUsageRecorder::FEATURE_CASH_BOOK, GeminiUsageLog::query()->sole()->feature);
    }

    #[Test]
    public function a_wallet_below_the_threshold_is_blocked_before_calling_ai(): void
    {
        $user = $this->userWith(29);
        Http::fake();

        $this->actingAs($user)->postJson(route('credit-cards.api.transactions.ai-extract'), [
            'file' => UploadedFile::fake()->create('a.wav', 20, 'audio/wav'),
        ])->assertStatus(402)->assertJsonPath('message', 'Số dư ví không đủ để dùng AI (cần tối thiểu 30đ). Vui lòng nhập tay.');

        // Nhiều ảnh cần ngưỡng theo số ảnh: 2 ảnh × 30đ = 60đ.
        $user->forceFill(['wallet_balance' => 59])->save();
        $this->actingAs($user)->postJson(route('credit-cards.api.transactions.ai-extract'), [
            'files' => [UploadedFile::fake()->image('1.jpg'), UploadedFile::fake()->image('2.jpg')],
        ])->assertStatus(402);

        Http::assertNothingSent();
        $this->assertSame(0, GeminiUsageLog::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame('59.00', number_format((float) $user->fresh()->wallet_balance, 2, '.', ''));
    }

    #[Test]
    public function the_fee_is_rounded_to_whole_dong_with_a_one_dong_minimum(): void
    {
        $this->assertSame('1', GeminiUsageRecorder::walletAmount('0.3000'));
        $this->assertSame('7', GeminiUsageRecorder::walletAmount('7.4999'));
        $this->assertSame('17', GeminiUsageRecorder::walletAmount('16.5000'));
        $this->assertSame('86', GeminiUsageRecorder::walletAmount('85.8000'));
    }

    #[Test]
    public function a_call_whose_fee_exceeds_the_balance_is_not_debited_and_never_goes_negative(): void
    {
        // Phí thực (85,8đ ⇒ 86đ) vượt số dư 40đ dù đã qua ngưỡng chặn 30đ.
        $user = $this->userWith(40);

        $pricing = $this->mock(\App\Services\CreditCard\Ai\GeminiPricing::class);
        $pricing->shouldReceive('compute')->andReturn([
            'text_tokens' => 0, 'image_tokens' => 0, 'audio_tokens' => 0, 'output_tokens' => 0,
            'cost_usd' => '0.003', 'usd_vnd' => '26000', 'markup' => '1.1', 'cost_vnd' => '78', 'charge_vnd' => '85.8',
        ]);

        $before = (float) $user->fresh()->wallet_balance;
        $big = app(GeminiUsageRecorder::class)->record($user->id, 'image', [], 1);

        $this->assertNull($big->wallet_transaction_id);
        $this->assertSame($before, (float) $user->fresh()->wallet_balance);
        $this->assertGreaterThanOrEqual(0, (float) $user->fresh()->wallet_balance);
    }
}
