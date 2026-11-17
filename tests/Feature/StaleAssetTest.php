<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaleAssetTest extends TestCase
{
    use RefreshDatabase;

    private function currentFile(string $entry): string
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);

        return $manifest[$entry]['file'];
    }

    public function test_html_pages_are_not_stored_by_browser(): void
    {
        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->get('/login')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_old_build_css_and_js_redirect_to_current_files(): void
    {
        $this->get('/build/assets/app-B0wy316P.css')
            ->assertRedirect('/build/'.$this->currentFile('resources/css/app.css'))
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertCookieMissing(config('session.cookie'));

        $this->get('/build/assets/app-YANisdxd.js')
            ->assertRedirect('/build/'.$this->currentFile('resources/js/app.js'));

        // Entry có dấu "-" trong tên, hash có "-"/"_".
        $this->get('/build/assets/in-app-browser-Ab_cd-12.js')
            ->assertRedirect('/build/'.$this->currentFile('resources/js/in-app-browser.js'));
    }

    public function test_page_build_matches_endpoint_and_changes_with_ui_version(): void
    {
        \App\Models\Setting::set(\App\Models\Setting::UI_HOME_VERSION, 'classic');
        $user = User::factory()->create();

        $page = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<meta name="ui-build" content="([^"]+)"/', $page, $m));

        $endpoint = $this->actingAs($user)->getJson(route('ui-build'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($m[1], $endpoint->json('build'));

        // Admin chuyển cả site sang giao diện 2: tab đang mở giao diện 1 nhận mã khác ⇒ tự tải lại.
        \App\Models\Setting::set(\App\Models\Setting::UI_HOME_VERSION, 'new');
        $this->assertNotSame($m[1], $this->actingAs($user)->getJson(route('ui-build'))->json('build'));
    }

    public function test_ui_build_requires_login_and_guest_pages_have_no_check(): void
    {
        $this->getJson(route('ui-build'))->assertUnauthorized();
        $this->get('/login')->assertDontSee('name="ui-build"', false);
    }

    public function test_link_request_from_outdated_page_is_rejected_without_creating_a_link(): void
    {
        $user = User::factory()->create();
        $post = fn (array $headers) => $this->actingAs($user)
            ->withHeaders($headers)
            ->postJson(route('link-requests.store'), ['original_url' => 'https://shopee.vn/product/1/2']);

        // Trang mở trước khi có mã phiên bản (VD tab giao diện 1 từ ngày 09/11): không gửi X-UI-Build.
        $post(['X-Forensic-Page-Id' => 'PAGE-old'])
            ->assertStatus(401)->assertHeader('X-Stale-Page', '1')->assertJson(['stale_page' => true]);

        // Mã cũ (giao diện / bản build đã đổi).
        $post(['X-Forensic-Page-Id' => 'PAGE-old', 'X-UI-Build' => 'classic-0000000000'])->assertStatus(401);

        $this->assertDatabaseCount('link_requests', 0);

        // Đá về /login ⇒ vẫn đăng nhập nên về thẳng trang chủ mới, không phải đăng nhập lại.
        $this->actingAs($user)->get('/login')->assertRedirect(route('dashboard'));
    }

    public function test_link_request_from_current_page_or_non_web_client_is_not_blocked(): void
    {
        $user = User::factory()->create();
        $build = app(\App\Services\UiVersionService::class)->buildFor($user);
        $post = fn (array $headers) => $this->actingAs($user)
            ->withHeaders($headers)
            ->postJson(route('link-requests.store'), ['original_url' => 'không phải link']);

        // Bị validate (422) = đã đi qua middleware, không bị chặn 401.
        $post(['X-Forensic-Page-Id' => 'PAGE-new', 'X-UI-Build' => $build])->assertStatus(422)->assertHeaderMissing('X-Stale-Page');
        $post([])->assertStatus(422)->assertHeaderMissing('X-Stale-Page');
    }

    public function test_unknown_assets_are_404(): void
    {
        $this->get('/build/assets/khong-co-gi12.css')->assertNotFound();
        $this->get('/build/assets/app-B0wy316P.css.map')->assertNotFound();
        $this->get('/build/assets/app-B0wy316P.png')->assertNotFound();
    }
}
