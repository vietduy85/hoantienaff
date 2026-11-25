<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\PolicyTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Services\CreditCard\CardOpeningInfoService;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Nút "Mở thẻ online" + "Liên hệ Sale" ở trang Lựa chọn thẻ và trang quản trị
 * "Quản trị thông tin mở thẻ" (Sale chung + link từng mẫu thẻ, lưu ở `settings`).
 */
class CardOpeningInfoTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $admin;

    private User $operator;

    private User $member;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        Permission::create(['name' => 'credit-cards.manage']);
        Role::create(['name' => 'Admin'])->givePermissionTo(['credit-cards.view', 'credit-cards.manage']);
        Role::create(['name' => 'Operator'])->givePermissionTo(['credit-cards.view']);

        $this->admin = User::factory()->create()->assignRole('Admin');
        $this->operator = User::factory()->create()->assignRole('Operator');
        $this->member = User::factory()->create();

        config(['credit_card.open_card_buttons' => 'admin']);
    }

    private function saveSale(string $phone = '0912 345 678', string $zalo = '0912345678'): void
    {
        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.open-info.sale'), ['name' => 'Chị Lan', 'phone' => $phone, 'zalo' => $zalo])
            ->assertRedirect(route('admin.credit-card.open-info.index'));
    }

    // ------------------------------------------------------------------
    // Trang quản trị
    // ------------------------------------------------------------------

    #[Test]
    public function admin_page_lists_every_system_template_and_hides_user_templates(): void
    {
        $a = $this->makeSystemTemplate(['name' => 'Thẻ Alpha']);
        $b = $this->makeSystemTemplate(['name' => 'Thẻ Beta', 'is_active' => false]);
        $own = PolicyTemplate::query()->create([
            'scope' => PolicyTemplate::SCOPE_USER, 'owner_user_id' => $this->member->id,
            'name' => 'Mẫu riêng của user', 'slug' => 'mau-rieng', 'is_active' => true,
        ]);

        $html = $this->actingAs($this->admin)->get(route('admin.credit-card.open-info.index'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('data-template-id="'.$a->id.'"', $html);
        $this->assertStringContainsString('data-template-id="'.$b->id.'"', $html, 'Mẫu đang ẩn vẫn liệt kê.');
        $this->assertStringNotContainsString('data-template-id="'.$own->id.'"', $html);
        $this->assertStringContainsString('chỉ tài khoản Admin thấy', $html);
        $this->assertStringContainsString('Lưu link mở thẻ', $html);
    }

    #[Test]
    public function viewer_without_manage_sees_read_only_page_and_cannot_save(): void
    {
        $this->makeSystemTemplate();

        $html = $this->actingAs($this->operator)->get(route('admin.credit-card.open-info.index'))
            ->assertOk()->getContent();
        $this->assertStringNotContainsString('Lưu link mở thẻ', $html);

        $this->actingAs($this->operator)->patch(route('admin.credit-card.open-info.sale'), ['phone' => '0912345678'])->assertForbidden();
        $this->actingAs($this->member)->get(route('admin.credit-card.open-info.index'))->assertForbidden();
    }

    #[Test]
    public function sale_info_is_validated_and_saved(): void
    {
        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.open-info.sale'), ['phone' => 'abc', 'zalo' => 'javascript:alert(1)'])
            ->assertSessionHasErrors(['phone', 'zalo']);
        $this->assertSame('', app(CardOpeningInfoService::class)->sale()['phone']);

        $this->saveSale();

        $contact = app(CardOpeningInfoService::class)->saleContact();
        $this->assertSame('Chị Lan', $contact['name']);
        $this->assertSame('0912 345 678', $contact['phone']);
        $this->assertSame('tel:0912345678', $contact['tel']);
        $this->assertSame('https://zalo.me/0912345678', $contact['zalo']);
    }

    #[Test]
    public function zalo_link_accepts_phone_or_zalo_me_only(): void
    {
        $this->assertSame('https://zalo.me/84912345678', CardOpeningInfoService::zaloUrl('+84 912 345 678'));
        $this->assertSame('https://zalo.me/g/abc123', CardOpeningInfoService::zaloUrl('https://zalo.me/g/abc123'));
        $this->assertSame('', CardOpeningInfoService::zaloUrl('javascript:alert(1)'));
        $this->assertSame('', CardOpeningInfoService::zaloUrl('https://evil.example/zalo.me/1'));
        $this->assertSame('', CardOpeningInfoService::zaloUrl(''));
    }

    #[Test]
    public function links_require_a_valid_http_url_when_enabled_and_ignore_non_system_ids(): void
    {
        $a = $this->makeSystemTemplate(['name' => 'Thẻ Alpha']);
        $b = $this->makeSystemTemplate(['name' => 'Thẻ Beta']);

        $this->actingAs($this->admin)->patch(route('admin.credit-card.open-info.links'), [
            'links' => [$a->id => ['enabled' => '1', 'url' => '']],
        ])->assertSessionHasErrors(['links.'.$a->id.'.url']);

        $this->actingAs($this->admin)->patch(route('admin.credit-card.open-info.links'), [
            'links' => [$a->id => ['enabled' => '1', 'url' => 'javascript:alert(1)']],
        ])->assertSessionHasErrors(['links.'.$a->id.'.url']);

        $this->actingAs($this->admin)->patch(route('admin.credit-card.open-info.links'), [
            'links' => [
                $a->id => ['enabled' => '1', 'url' => 'https://bank.example/mo-the-alpha'],
                $b->id => ['enabled' => '0', 'url' => 'https://bank.example/mo-the-beta'],
                999999 => ['enabled' => '1', 'url' => 'https://bank.example/khong-ton-tai'],
            ],
        ])->assertRedirect(route('admin.credit-card.open-info.index'))->assertSessionHasNoErrors();

        $links = app(CardOpeningInfoService::class)->links();
        $this->assertSame(['url' => 'https://bank.example/mo-the-alpha', 'enabled' => true], $links[$a->id]);
        $this->assertSame(['url' => 'https://bank.example/mo-the-beta', 'enabled' => false], $links[$b->id], 'Tắt nhưng vẫn giữ link để bật lại.');
        $this->assertArrayNotHasKey(999999, $links);

        $view = app(CardOpeningInfoService::class)->forViewer($this->admin);
        $this->assertSame([$a->id => 'https://bank.example/mo-the-alpha'], $view['online'], 'Chỉ thẻ đang bật mới có nút.');
    }

    // ------------------------------------------------------------------
    // Trang Lựa chọn thẻ
    // ------------------------------------------------------------------

    #[Test]
    public function compare_page_shows_buttons_to_admin_only_while_in_admin_mode(): void
    {
        $a = $this->makeSystemTemplate(['name' => 'Thẻ Alpha']);
        $this->saveSale();
        Setting::set(CardOpeningInfoService::KEY_LINKS, json_encode([$a->id => ['url' => 'https://bank.example/mo-the-alpha', 'enabled' => true]]));

        $adminHtml = $this->actingAs($this->admin)->get(route('credit-cards.compare'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="open-card-sale-modal"', $adminHtml);
        $this->assertStringContainsString('data-testid="open-card-sale-bar"', $adminHtml);
        $this->assertStringContainsString('data-testid="open-card-online"', $adminHtml);
        $this->assertStringContainsString('mo-the-alpha', $adminHtml);
        $this->assertStringContainsString('0912345678', $adminHtml);
        $this->assertStringContainsString('Ch\\\\u1ecb Lan', $adminHtml, 'Tên sale (JSON escape) có trong cấu hình trang.');

        $memberHtml = $this->actingAs($this->member)->get(route('credit-cards.compare'))->assertOk()->getContent();
        $this->assertStringNotContainsString('open-card-sale-modal', $memberHtml);
        $this->assertStringNotContainsString('open-card-online', $memberHtml);
        $this->assertStringNotContainsString('mo-the-alpha', $memberHtml);
        $this->assertStringNotContainsString('0912345678', $memberHtml, 'SĐT/Zalo sale không lộ ra trang của user thường.');
        $this->assertStringNotContainsString('u1ecb Lan', $memberHtml);
    }

    #[Test]
    public function visibility_switch_controls_who_sees_the_buttons(): void
    {
        $this->saveSale();

        config(['credit_card.open_card_buttons' => 'all']);
        $this->actingAs($this->member)->get(route('credit-cards.compare'))->assertOk()->assertSee('open-card-sale-modal', false);

        config(['credit_card.open_card_buttons' => 'off']);
        $this->actingAs($this->admin)->get(route('credit-cards.compare'))->assertOk()->assertDontSee('open-card-sale-modal', false);
    }

    #[Test]
    public function sale_bar_is_hidden_until_sale_contact_is_filled(): void
    {
        $html = $this->actingAs($this->admin)->get(route('credit-cards.compare'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="open-card-sale-bar"', $html);
    }
}
