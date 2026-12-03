<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectToCanonicalHost;
use Tests\TestCase;

/**
 * Tên miền cũ hoantien.xyz → hoantienpro.vn (qua /chuyen-ten-mien để hiện thông báo một lần).
 * Chỉ bật khi callback Google đã ở tên miền mới, để đăng nhập Google không tạo phiên ở
 * tên miền cũ rồi bị mất khi chuyển hướng.
 */
class CanonicalHostRedirectTest extends TestCase
{
    private function useNewGoogleCallback(): void
    {
        config(['services.google.redirect' => 'https://hoantienpro.vn/auth/google/callback']);
    }

    public function test_legacy_host_get_redirects_to_new_domain_through_notice_route_keeping_path_and_query(): void
    {
        $this->useNewGoogleCallback();

        $this->get('https://hoantien.xyz/thetindung?a=1')
            ->assertRedirect('https://hoantienpro.vn/chuyen-ten-mien?to='.rawurlencode('/thetindung?a=1'));

        $this->get('https://www.hoantien.xyz/dashboard')
            ->assertRedirect('https://hoantienpro.vn/chuyen-ten-mien?to='.rawurlencode('/dashboard'));
    }

    public function test_no_redirect_while_google_callback_still_points_to_old_domain(): void
    {
        config(['services.google.redirect' => 'https://hoantien.xyz/auth/google/callback']);

        $location = (string) $this->get('https://hoantien.xyz/thetindung')->headers->get('Location');

        $this->assertStringNotContainsString('hoantienpro.vn', $location);
    }

    public function test_new_domain_is_not_redirected(): void
    {
        $this->useNewGoogleCallback();

        $r = $this->get('https://hoantienpro.vn/login');
        $this->assertNotSame('https://hoantienpro.vn/login', $r->headers->get('Location'));
        $this->assertTrue($r->isOk() || $r->isRedirect());
    }

    public function test_legacy_host_post_api_and_google_callback_are_not_redirected(): void
    {
        $this->useNewGoogleCallback();

        foreach ([
            $this->post('https://hoantien.xyz/login', []),
            $this->get('https://hoantien.xyz/auth/google/callback'),
            $this->get('https://hoantien.xyz/api/agent/v1/ping'),
        ] as $response) {
            $this->assertStringNotContainsString('hoantienpro.vn', (string) $response->headers->get('Location'));
        }
    }

    public function test_notice_route_flags_session_and_returns_to_original_path(): void
    {
        $this->get('https://hoantienpro.vn/chuyen-ten-mien?to='.rawurlencode('/thetindung?a=1'))
            ->assertRedirect('https://hoantienpro.vn/thetindung?a=1')
            ->assertSessionHas(RedirectToCanonicalHost::SESSION_FLAG, true);
    }

    public function test_notice_route_never_redirects_off_site(): void
    {
        foreach (['https://evil.com', '//evil.com', '/\evil.com', 'evil.com', ''] as $to) {
            $this->get('https://hoantienpro.vn/chuyen-ten-mien?to='.rawurlencode($to))
                ->assertRedirect('https://hoantienpro.vn');
        }
    }

    public function test_notice_shows_once_for_moved_users_only(): void
    {
        // Vào thẳng tên miền mới: không có thông báo.
        $this->get('https://hoantienpro.vn/')->assertDontSee('domain-moved-notice', false);

        // Được chuyển từ tên miền cũ: có thông báo.
        $this->withSession([RedirectToCanonicalHost::SESSION_FLAG => true])
            ->get('https://hoantienpro.vn/')
            ->assertSee('id="domain-moved-notice"', false)
            ->assertSee('HoanTienPro.VN');

        // Đã bấm OK (cookie): không hiện lại.
        $this->withSession([RedirectToCanonicalHost::SESSION_FLAG => true])
            ->withUnencryptedCookie(RedirectToCanonicalHost::ACK_COOKIE, '1')
            ->get('https://hoantienpro.vn/')
            ->assertDontSee('id="domain-moved-notice"', false);
    }
}
