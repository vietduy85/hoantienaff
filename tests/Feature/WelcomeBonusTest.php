<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tài khoản MỚI được cộng 1.000đ chào mừng vào ví — đúng một lần, có dòng lịch sử ví.
 */
class WelcomeBonusTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_new_registration_gets_the_welcome_bonus_once(): void
    {
        $this->post('/register', [
            'username' => 'newbie',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect();

        $user = User::query()->where('username', 'newbie')->sole();
        $tx = WalletTransaction::query()->where('user_id', $user->id)->sole();

        $this->assertSame('1000.00', number_format((float) $user->wallet_balance, 2, '.', ''));
        $this->assertSame(WalletTransaction::TYPE_BONUS, $tx->type);
        $this->assertSame(WalletTransaction::DIRECTION_CREDIT, $tx->direction);
        $this->assertSame('Chào mừng bạn đến HoanTienPro.VN', $tx->description);
        $this->assertSame('0.00', number_format((float) $user->total_earned, 2, '.', ''), 'Không tính là tiền hoàn đã kiếm.');

        // Gọi lại không cộng thêm.
        $this->assertNull(app(WalletService::class)->creditWelcomeBonus($user));
        $this->assertSame('1000.00', number_format((float) $user->fresh()->wallet_balance, 2, '.', ''));
    }

    #[Test]
    public function a_new_google_account_gets_it_when_the_profile_is_completed(): void
    {
        $user = User::factory()->create(['username' => null]);

        $this->actingAs($user)
            ->withSession(['welcome_bonus_user_id' => $user->id])
            ->post(route('complete-profile.store'), ['username' => 'gnewbie', 'name' => 'G New'])
            ->assertRedirect();

        $this->assertSame('1000.00', number_format((float) $user->fresh()->wallet_balance, 2, '.', ''));
    }

    #[Test]
    public function an_older_account_completing_its_profile_gets_nothing(): void
    {
        $user = User::factory()->create(['username' => null]);

        $this->actingAs($user)
            ->post(route('complete-profile.store'), ['username' => 'olduser', 'name' => 'Old'])
            ->assertRedirect();

        $this->assertSame(0, WalletTransaction::query()->where('user_id', $user->id)->count());
    }

    #[Test]
    public function the_bonus_can_be_switched_off(): void
    {
        config(['services.wallet.welcome_bonus' => 0]);

        $this->post('/register', ['username' => 'nobonus', 'password' => 'password', 'password_confirmation' => 'password']);

        $this->assertSame(0, WalletTransaction::query()->count());
    }
}
