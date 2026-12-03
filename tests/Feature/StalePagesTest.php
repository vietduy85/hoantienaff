<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\UiVersionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Admin thấy người dùng đang mở trang phiên bản cũ (để nhắc họ tải lại) và biết khi họ đã sang bản mới. */
class StalePagesTest extends TestCase
{
    use RefreshDatabase;

    private const IPHONE_CHROME = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_6_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/157.0.8103.37 Mobile/15E148 Safari/604.1';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        Role::findOrCreate('Admin', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    private function openPage(User $user, ?string $build): void
    {
        $headers = ['X-Requested-With' => 'XMLHttpRequest', 'User-Agent' => self::IPHONE_CHROME];
        if ($build !== null) {
            $headers['X-UI-Build'] = $build;
        }
        $this->actingAs($user)->withHeaders($headers)->getJson(route('csrf-token'))->assertOk();
    }

    private function adminPage()
    {
        return $this->actingAs($this->admin)->get(route('admin.ui-version.index'))->assertOk();
    }

    public function test_user_opening_an_old_page_is_listed_with_warning_and_guide(): void
    {
        $user = User::factory()->create(['name' => 'Duy Tu']);
        $this->openPage($user, null);

        $this->adminPage()
            ->assertSee('data-testid="stale-pages-warning"', false)
            ->assertSee('Duy Tu')
            ->assertSee('iPhone · Chrome')
            ->assertSee('Vẫn bản cũ')
            ->assertSee('đóng hẳn tab hoantienpro.vn');
    }

    public function test_user_is_marked_updated_after_opening_the_current_page(): void
    {
        $user = User::factory()->create(['name' => 'Duy Tu']);
        $this->openPage($user, 'new-cu0000000');
        $this->openPage($user, app(UiVersionService::class)->buildFor($user));

        $this->adminPage()
            ->assertSee('Duy Tu')
            ->assertSee('Đã sang bản mới')
            ->assertDontSee('data-testid="stale-pages-warning"', false);
    }

    public function test_current_pages_and_non_page_requests_are_not_recorded(): void
    {
        $user = User::factory()->create(['name' => 'Nguoi Moi']);
        $this->openPage($user, app(UiVersionService::class)->buildFor($user));
        // Không phải trang gọi (không có X-Requested-With) ⇒ bỏ qua.
        $this->actingAs($user)->getJson(route('csrf-token'))->assertOk();

        $this->adminPage()->assertDontSee('Nguoi Moi')->assertSee('Chưa ghi nhận ai mở phiên bản cũ');
    }

    public function test_link_from_old_page_is_recorded(): void
    {
        $user = User::factory()->create(['name' => 'Bam Tao Link']);
        $this->actingAs($user)->withHeaders(['X-Forensic-Page-Id' => 'PAGE-old'])
            ->postJson(route('link-requests.store'), ['original_url' => 'https://shopee.vn/product/1/2'])
            ->assertStatus(401);

        $this->adminPage()->assertSee('Bam Tao Link')->assertSee('bấm Tạo link');
    }
}
