<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\PolicyTemplate;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Lưu ý" (`user_notice`) và "Danh mục tuỳ chọn" (`option_hint`) của chính sách hệ
 * thống: admin sửa trên trang Xem chính sách, người dùng thấy ở form tạo/sửa thẻ.
 */
class PolicyUserNoticeTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $manager;

    private User $viewer;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        Permission::create(['name' => 'credit-cards.manage']);
        Role::create(['name' => 'Admin'])->givePermissionTo(['credit-cards.view', 'credit-cards.manage']);

        $this->manager = User::factory()->create();
        $this->manager->assignRole('Admin');
        $this->viewer = User::factory()->create()->givePermissionTo('credit-cards.view');
    }

    private function makeTemplate(array $attributes = []): PolicyTemplate
    {
        return PolicyTemplate::create(array_merge([
            'scope' => PolicyTemplate::SCOPE_SYSTEM,
            'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
            'name' => 'Thẻ có lưu ý',
            'slug' => 'the-co-luu-y-'.uniqid(),
            'is_builtin' => true,
            'is_active' => true,
        ], $attributes));
    }

    #[Test]
    public function manager_can_edit_notice_and_option_hint_and_blank_clears_them(): void
    {
        $template = $this->makeTemplate();

        $this->actingAs($this->manager)
            ->patchJson(route('admin.credit-card-policies.api.update', $template->id), [
                'user_notice' => "• Loại trừ: Rút tiền mặt.\n• Shopee không thuộc nhóm online.",
                'option_hint' => 'Chọn 1 trong 3 nhóm 20%.',
            ])
            ->assertOk()
            ->assertJsonPath('data.user_notice', "• Loại trừ: Rút tiền mặt.\n• Shopee không thuộc nhóm online.")
            ->assertJsonPath('data.option_hint', 'Chọn 1 trong 3 nhóm 20%.');

        $this->actingAs($this->manager)
            ->patchJson(route('admin.credit-card-policies.api.update', $template->id), ['option_hint' => '   '])
            ->assertOk();

        $template->refresh();
        $this->assertNull($template->option_hint, 'Ô trống ⇒ xoá gợi ý.');
        $this->assertNotNull($template->user_notice, 'Không gửi field ⇒ giữ nguyên.');
    }

    #[Test]
    public function viewer_cannot_edit_but_sees_notice_on_show_page(): void
    {
        $template = $this->makeTemplate(['user_notice' => 'Không hoàn cho MCC 6011.']);

        $this->actingAs($this->viewer)
            ->patchJson(route('admin.credit-card-policies.api.update', $template->id), ['user_notice' => 'x'])
            ->assertForbidden();

        $this->actingAs($this->viewer)
            ->get(route('admin.credit-card-policies.show', $template->id))
            ->assertOk()
            ->assertSee('Lưu ý cho người dùng')
            ->assertSee('Không hoàn cho MCC 6011.')
            ->assertDontSee('data-testid="policy-user-notice-input"', false);

        $this->actingAs($this->manager)
            ->get(route('admin.credit-card-policies.show', $template->id))
            ->assertOk()
            ->assertSee('data-testid="policy-user-notice-input"', false)
            ->assertSee('data-testid="policy-option-hint-input"', false);
    }

    #[Test]
    public function only_a_manager_can_switch_the_cashback_cycle(): void
    {
        $template = $this->makeTemplate();
        $this->assertSame(PolicyTemplate::CYCLE_STATEMENT, $template->fresh()->cashback_cycle, 'Mặc định theo kỳ sao kê.');

        $this->actingAs($this->manager)
            ->get(route('admin.credit-card-policies.show', $template->id))
            ->assertOk()
            ->assertSee('Chu kỳ tính hoàn tiền')
            ->assertSee('Chuyển sang tính theo tháng dương lịch')
            ->assertSee('data-testid="policy-cashback-cycle-toggle"', false);

        $this->actingAs($this->manager)
            ->patchJson(route('admin.credit-card-policies.api.update', $template->id), ['cashback_cycle' => 'calendar_month'])
            ->assertOk()
            ->assertJsonPath('data.cashback_cycle', 'calendar_month');
        $this->assertTrue($template->fresh()->usesCalendarMonth());

        $this->actingAs($this->manager)
            ->patchJson(route('admin.credit-card-policies.api.update', $template->id), ['cashback_cycle' => 'weekly'])
            ->assertUnprocessable();

        $this->actingAs($this->viewer)
            ->patchJson(route('admin.credit-card-policies.api.update', $template->id), ['cashback_cycle' => 'statement'])
            ->assertForbidden();
        $this->assertTrue($template->fresh()->usesCalendarMonth());

        $this->actingAs($this->viewer)
            ->get(route('admin.credit-card-policies.show', $template->id))
            ->assertOk()
            ->assertSee('Theo tháng dương lịch')
            ->assertDontSee('data-testid="policy-cashback-cycle-toggle"', false);
    }

    #[Test]
    public function edit_page_shows_prefilled_notice_and_option_hint_inputs(): void
    {
        $template = $this->makeTemplate([
            'user_notice' => 'Notice tren trang sua',
            'option_hint' => 'Hint tren trang sua',
        ]);

        $this->actingAs($this->manager)
            ->get(route('admin.credit-card-policies.edit', $template->id))
            ->assertOk()
            ->assertSee('Lưu ý cho người dùng')
            ->assertSee('data-testid="policy-user-notice-input"', false)
            ->assertSee('data-testid="policy-option-hint-input"', false)
            ->assertSee('Notice tren trang sua')
            ->assertSee('Hint tren trang sua');
    }

    #[Test]
    public function card_form_ships_notice_hint_guide_and_collapsed_details(): void
    {
        $this->makeTemplate([
            'name' => 'Cake 2in1 test',
            // Không dấu: state của trang được nhúng dạng JSON (`@js`) nên ký tự có
            // dấu bị escape \uXXXX.
            'user_notice' => 'Notice loai tru MCC test',
            'option_hint' => 'Hint danh muc tuy chon test',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('credit-cards.manage'))
            ->assertOk()
            ->assertSee('Notice loai tru MCC test')
            ->assertSee('Hint danh muc tuy chon test')
            ->assertSee('data-testid="policy-template-guide"', false)
            ->assertSee('Template này theo chính sách ngân hàng', false)
            ->assertSee('data-testid="policy-user-notice"', false)
            ->assertSee('data-testid="policy-option-hint"', false)
            ->assertSee('data-testid="policy-details-toggle"', false)
            ->assertSee('x-show="policyDetailsOpen"', false)
            // Danh sách mẫu: nhóm gợi ý + TẤT CẢ mẫu hệ thống (không còn ẩn theo ngân hàng/tên thẻ).
            ->assertSee('Gợi ý cho thẻ này')
            ->assertSee('Tất cả chính sách hệ thống')
            ->assertSee('x-for="group in templateGroups"', false)
            // Ô chọn chính sách có ô tìm kiếm (lọc theo ký tự gõ vào).
            ->assertSee('data-testid="policy-template-search"', false)
            ->assertSee('x-model="templateQuery"', false)
            ->assertSee('fillBankFromTemplate()', false);
    }
}
