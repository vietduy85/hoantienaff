<?php

namespace Tests\Feature\Admin;

use App\Models\CreditCard\MccCode;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Quản trị → Mã MCC & danh mục": xem (credit-cards.view), sửa/thêm (credit-cards.manage).
 */
class CreditCardMccCodeAdminTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $viewer;

    private User $manager;

    private User $member;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        Permission::create(['name' => 'credit-cards.manage']);

        $this->viewer = User::factory()->create()->givePermissionTo('credit-cards.view');
        $this->manager = User::factory()->create()->givePermissionTo(['credit-cards.view', 'credit-cards.manage']);
        $this->member = User::factory()->create();
    }

    #[Test]
    public function viewer_sees_the_list_and_filters_unmapped_codes(): void
    {
        $category = $this->makeSystemCategory(['slug' => 'sieu-thi-tien-loi', 'name' => 'Siêu thị']);
        MccCode::create(['mcc' => '5411', 'description_vi' => 'Siêu thị', 'default_category_id' => $category->id]);
        MccCode::create(['mcc' => '6011', 'description_vi' => 'Rút tiền ATM']);

        $this->actingAs($this->viewer)
            ->get(route('admin.credit-card.mcc-codes.index'))
            ->assertOk()
            ->assertSee('5411')
            ->assertSee('6011')
            ->assertDontSee('name="description_vi"', false);

        $this->actingAs($this->viewer)
            ->get(route('admin.credit-card.mcc-codes.index', ['category' => 'none']))
            ->assertOk()
            ->assertSee('6011')
            ->assertDontSee('>5411<', false);

        $this->actingAs($this->member)->get(route('admin.credit-card.mcc-codes.index'))->assertForbidden();
    }

    #[Test]
    public function manager_can_set_the_default_category_and_add_a_code(): void
    {
        $category = $this->makeSystemCategory(['slug' => 'nha-thuoc', 'name' => 'Nhà thuốc']);
        $code = MccCode::create(['mcc' => '5912', 'description_vi' => 'Nhà thuốc']);

        $this->actingAs($this->manager)
            ->patch(route('admin.credit-card.mcc-codes.update', $code), [
                'description_vi' => 'Cửa hàng thuốc',
                'keywords' => 'long châu, pharmacity',
                'default_category_id' => $category->id,
            ])
            ->assertRedirect();

        $code->refresh();
        $this->assertSame('Cửa hàng thuốc', $code->description_vi);
        $this->assertSame((int) $category->id, $code->default_category_id);

        $this->actingAs($this->manager)
            ->post(route('admin.credit-card.mcc-codes.store'), [
                'mcc' => '5999',
                'description_vi' => 'Bán lẻ khác',
            ])
            ->assertRedirect();
        $this->assertNotNull(MccCode::query()->forCode('5999')->first());

        // Trùng mã / mã sai định dạng / danh mục không phải hệ thống ⇒ từ chối.
        $this->actingAs($this->manager)
            ->post(route('admin.credit-card.mcc-codes.store'), ['mcc' => '5999', 'description_vi' => 'x'])
            ->assertSessionHasErrors('mcc');
        $this->actingAs($this->manager)
            ->post(route('admin.credit-card.mcc-codes.store'), ['mcc' => '59a', 'description_vi' => 'x'])
            ->assertSessionHasErrors('mcc');
        $userCategory = $this->makeUserCategory($this->manager->id);
        $this->actingAs($this->manager)
            ->patch(route('admin.credit-card.mcc-codes.update', $code), [
                'description_vi' => 'x',
                'default_category_id' => $userCategory->id,
            ])
            ->assertSessionHasErrors('default_category_id');
    }

    #[Test]
    public function viewer_cannot_change_codes(): void
    {
        $code = MccCode::create(['mcc' => '5411', 'description_vi' => 'Siêu thị']);

        $this->actingAs($this->viewer)
            ->patch(route('admin.credit-card.mcc-codes.update', $code), ['description_vi' => 'Đổi'])
            ->assertForbidden();
        $this->actingAs($this->viewer)
            ->post(route('admin.credit-card.mcc-codes.store'), ['mcc' => '1234', 'description_vi' => 'x'])
            ->assertForbidden();

        $this->assertSame('Siêu thị', $code->refresh()->description_vi);
    }

    #[Test]
    public function every_mapped_slug_in_the_data_file_is_a_seeded_system_category(): void
    {
        $slugs = array_unique(array_values(require database_path('data/mcc_default_categories.php')));

        app(\Database\Seeders\CreditCardSeeder::class)->run();
        $existing = \App\Models\CreditCard\Category::query()->where('scope', 'system')->pluck('slug')->all();

        // dien-may, nha-sach, cua-hang-tien-loi, cham-soc-sac-dep, nha-thuoc chỉ có trên DB live
        // (admin tạo) — migration bỏ qua slug thiếu nên không lỗi.
        $liveOnly = ['dien-may', 'nha-sach', 'cua-hang-tien-loi', 'cham-soc-sac-dep', 'nha-thuoc'];
        $this->assertSame([], array_values(array_diff($slugs, $existing, $liveOnly)), 'Slug danh mục không tồn tại.');
    }
}
