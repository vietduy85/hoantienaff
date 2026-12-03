<?php

namespace Tests\Feature;

use App\Http\Controllers\DomainMovedController;
use App\Http\Middleware\RedirectToCanonicalHost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Bảng thông báo đổi tên miền nhắc đúng email Google user đã dùng ở tên miền cũ
 * (đã che bớt), để họ không đăng nhập nhầm Gmail khác rồi tưởng mất số dư.
 */
class DomainMovedEmailHintTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.redirect' => 'https://hoantienpro.vn/auth/google/callback']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_mask_keeps_enough_to_recognise(): void
    {
        $this->assertSame('linh•••94@gmail.com', DomainMovedController::maskEmail('linhvtn130794@gmail.com'));
        $this->assertSame('a•••@gmail.com', DomainMovedController::maskEmail('abc@gmail.com'));
    }

    public function test_logged_in_user_on_old_domain_sees_their_masked_email_on_new_domain(): void
    {
        $user = User::factory()->create(['email' => 'linhvtn130794@gmail.com']);

        $location = $this->actingAs($user)->get('https://hoantien.xyz/')->headers->get('Location');

        $this->assertStringStartsWith('https://hoantienpro.vn/chuyen-ten-mien?to=%2F&h=', $location);
        $this->assertStringNotContainsString('linhvtn130794', urldecode($location));

        // Tên miền mới: phiên khác, chưa đăng nhập.
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->get($location)->assertSessionHas(RedirectToCanonicalHost::SESSION_EMAIL, 'linh•••94@gmail.com');

        $this->get('https://hoantienpro.vn/')
            ->assertSee('data-testid="domain-moved-email"', false)
            ->assertSee('linh•••94@gmail.com')
            ->assertDontSee('linhvtn130794@gmail.com');
    }

    public function test_guest_gets_generic_reminder_without_email(): void
    {
        $location = $this->get('https://hoantien.xyz/')->headers->get('Location');
        $this->assertStringNotContainsString('&h=', $location);

        $this->get($location);
        $this->get('https://hoantienpro.vn/')
            ->assertSee('đúng Gmail bạn đã dùng trước đây')
            ->assertDontSee('data-testid="domain-moved-email"', false);
    }

    public function test_expired_or_forged_hint_is_ignored(): void
    {
        $user = User::factory()->create(['email' => 'linhvtn130794@gmail.com']);

        $old = Crypt::encryptString(json_encode(['u' => $user->id, 't' => now()->subMinutes(30)->timestamp]));
        $this->get('https://hoantienpro.vn/chuyen-ten-mien?to=%2F&h='.rawurlencode($old))
            ->assertSessionMissing(RedirectToCanonicalHost::SESSION_EMAIL);

        $this->get('https://hoantienpro.vn/chuyen-ten-mien?to=%2F&h=rac-khong-hop-le')
            ->assertSessionMissing(RedirectToCanonicalHost::SESSION_EMAIL)
            ->assertRedirect('https://hoantienpro.vn');
    }
}
