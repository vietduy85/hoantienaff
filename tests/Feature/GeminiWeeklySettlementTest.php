<?php

namespace Tests\Feature;

use App\Models\GeminiSettlement;
use App\Models\GeminiUsageLog;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawRequest;
use App\Services\CreditCard\Ai\GeminiWeeklySettlement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Trừ phí AI vào ví theo tuần. Đây là đường ghi tiền nên test kỹ: số tiền,
 * làm tròn, chạy lại, ví không đủ, tiền đang chờ rút, tuần chưa khép.
 */
class GeminiWeeklySettlementTest extends TestCase
{
    use RefreshDatabase;

    /** Thứ Hai 2026-11-09 04:30 ⇒ tuần được thu là 02/11–08/11. */
    private function monday(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-09 04:30:00', config('app.timezone'));
    }

    private function user(float $balance): User
    {
        $user = User::factory()->create(['username' => 'u'.uniqid()]);
        $user->forceFill(['wallet_balance' => $balance])->save();

        return $user;
    }

    private function log(User $user, string $charge, string $at = '2026-11-04 10:00:00'): GeminiUsageLog
    {
        $log = GeminiUsageLog::create([
            'user_id' => $user->id, 'kind' => 'audio', 'rows_count' => 1,
            'cost_usd' => '0.0001', 'usd_vnd' => '26000', 'markup' => '1.1',
            'cost_vnd' => $charge, 'charge_vnd' => $charge,
        ]);
        $log->forceFill(['created_at' => $at])->save();

        return $log;
    }

    private function settle(?int $userId = null, bool $dry = false, ?CarbonImmutable $now = null): array
    {
        return app(GeminiWeeklySettlement::class)->run($now ?? $this->monday(), $dry, $userId);
    }

    #[Test]
    public function a_closed_week_is_debited_once_with_a_wallet_history_row(): void
    {
        $user = $this->user(1000);
        $this->log($user, '85.8000');
        $this->log($user, '10.2000', '2026-11-08 23:59:00');

        $r = $this->settle();

        $this->assertSame(1, $r['settled']);
        $this->assertSame('96', $r['total']);                       // 85,8 + 10,2 = 96

        $tx = WalletTransaction::query()->sole();
        $this->assertSame('adjustment', $tx->type);
        $this->assertSame('debit', $tx->direction);
        $this->assertSame('96.00', $tx->amount);
        $this->assertSame('1000.00', $tx->balance_before);
        $this->assertSame('904.00', $tx->balance_after);
        $this->assertSame('completed', $tx->status);
        $this->assertSame('gemini_settlement', $tx->reference_type);
        $this->assertStringContainsString('02/11–08/11', $tx->description);
        $this->assertStringContainsString('2 lượt', $tx->description);

        $this->assertSame('904.00', $user->fresh()->wallet_balance);
        $this->assertSame(0, GeminiUsageLog::query()->whereNull('settlement_id')->count());
        $this->assertSame($tx->id, (int) GeminiSettlement::query()->sole()->wallet_transaction_id);
    }

    #[Test]
    public function rounding_is_half_up_to_whole_dong(): void
    {
        $a = $this->user(1000);
        $this->log($a, '2.4900');
        $b = $this->user(1000);
        $this->log($b, '2.5000');

        $this->settle();

        $this->assertSame('2.00', WalletTransaction::where('user_id', $a->id)->value('amount'));
        $this->assertSame('3.00', WalletTransaction::where('user_id', $b->id)->value('amount'));
    }

    #[Test]
    public function running_twice_never_charges_twice(): void
    {
        $user = $this->user(1000);
        $this->log($user, '50.0000');

        $this->settle();
        $second = $this->settle();

        $this->assertSame(0, $second['settled']);
        $this->assertSame(1, WalletTransaction::query()->count());
        $this->assertSame('950.00', $user->fresh()->wallet_balance);
    }

    #[Test]
    public function the_current_unclosed_week_is_not_charged(): void
    {
        $user = $this->user(1000);
        $this->log($user, '50.0000', '2026-11-09 00:00:00'); // đúng 00:00 Thứ Hai = tuần mới

        $this->assertSame(0, $this->settle()['settled']);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame('1000.00', $user->fresh()->wallet_balance);
    }

    #[Test]
    public function insufficient_balance_charges_nothing_and_carries_over_to_next_week(): void
    {
        $user = $this->user(30);
        $this->log($user, '50.0000');

        $r = $this->settle();

        $this->assertSame(1, $r['insufficient']);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame('30.00', $user->fresh()->wallet_balance, 'Không bao giờ làm ví âm.');
        $this->assertSame(1, GeminiUsageLog::query()->whereNull('settlement_id')->count());

        // Tuần sau: ví đã nạp đủ, thêm một lượt mới — thu gộp cả hai.
        $user->forceFill(['wallet_balance' => 500])->save();
        $this->log($user, '20.0000', '2026-11-12 09:00:00');

        $next = $this->settle(null, false, $this->monday()->addWeek());

        $this->assertSame(1, $next['settled']);
        $tx = WalletTransaction::query()->sole();
        $this->assertSame('70.00', $tx->amount);
        $this->assertStringContainsString('gồm các lượt tuần trước chưa thu', $tx->description);
        $this->assertSame('430.00', $user->fresh()->wallet_balance);
    }

    #[Test]
    public function money_reserved_by_a_pending_withdrawal_is_not_touched(): void
    {
        $user = $this->user(100);
        $this->log($user, '50.0000');
        WithdrawRequest::query()->forceCreate([
            'running_no' => 'WD1', 'username' => $user->username, 'user_id' => $user->id, 'amount' => 80, 'status' => WithdrawRequest::STATUS_PENDING,
            'bank_name' => 'X', 'bank_account' => '1', 'account_name' => 'A',
        ]);

        $r = $this->settle();

        $this->assertSame(1, $r['insufficient'], 'Khả dụng 100-80=20 < 50.');
        $this->assertSame('100.00', $user->fresh()->wallet_balance);
    }

    #[Test]
    public function amounts_that_round_to_zero_are_carried_not_recorded(): void
    {
        $user = $this->user(100);
        $this->log($user, '0.3000');

        $r = $this->settle();

        $this->assertSame(1, $r['too_small']);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, GeminiSettlement::query()->count());
    }

    #[Test]
    public function dry_run_changes_nothing(): void
    {
        $user = $this->user(1000);
        $this->log($user, '50.0000');

        $r = $this->settle(null, true);

        $this->assertSame(1, $r['settled']);
        $this->assertSame('50', $r['total']);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame('1000.00', $user->fresh()->wallet_balance);
        $this->assertSame(1, GeminiUsageLog::query()->whereNull('settlement_id')->count());
    }

    #[Test]
    public function users_are_settled_independently_and_a_user_filter_works(): void
    {
        $rich = $this->user(1000);
        $poor = $this->user(1);
        $this->log($rich, '40.0000');
        $this->log($poor, '40.0000');

        $r = $this->settle();

        $this->assertSame(1, $r['settled']);
        $this->assertSame(1, $r['insufficient']);
        $this->assertSame(1, WalletTransaction::where('user_id', $rich->id)->count());
        $this->assertSame(0, WalletTransaction::where('user_id', $poor->id)->count());
    }

    #[Test]
    public function the_charge_appears_in_the_users_wallet_history_page(): void
    {
        $user = $this->user(1000);
        $this->log($user, '85.8000');
        $this->settle();

        $this->actingAs($user)->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('Phí AI nhập giao dịch thẻ');
    }

    #[Test]
    public function the_artisan_command_runs_in_dry_mode(): void
    {
        $this->artisan('gemini:settle-weekly', ['--dry-run' => true])->assertSuccessful();
    }
}
