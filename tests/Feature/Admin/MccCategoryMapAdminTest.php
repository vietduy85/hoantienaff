<?php

namespace Tests\Feature\Admin;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\User;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\PolicyMccCategoryMapPresenter;
use App\Services\CreditCard\PolicyMccProfileService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Quản trị → Ánh xạ MCC → danh mục": xem theo chính sách, sinh lại từ hồ sơ MCC,
 * thêm/xoá dòng; người chỉ có quyền xem không ghi được.
 */
class MccCategoryMapAdminTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $viewer;

    private User $manager;

    private PolicyTemplate $shinhan;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        app(CreditCardSeeder::class)->run();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'credit-cards.view']);
        Permission::firstOrCreate(['name' => 'credit-cards.manage']);
        $this->viewer = User::factory()->create()->givePermissionTo('credit-cards.view');
        $this->manager = User::factory()->create()->givePermissionTo(['credit-cards.view', 'credit-cards.manage']);

        $this->shinhan = PolicyTemplate::query()->system()->where('slug', 'shinhan-supreme-visa')->firstOrFail();
        MccCode::create(['mcc' => '8211', 'description_vi' => 'Trường tiểu học, trung học', 'verification_status' => 'verified']);
        MccCode::create(['mcc' => '0742', 'description_vi' => 'Thú y', 'verification_status' => 'verified']);
        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $this->shinhan->id,
            'name' => 'Shinhan Supreme (test)',
            'included' => [['category_name' => 'Giáo dục', 'codes' => ['8211']], ['category_name' => 'Thú cưng', 'codes' => ['0742']]],
            'excluded' => [],
        ]);
    }

    #[Test]
    public function manager_rebuilds_adds_and_deletes_mappings(): void
    {
        $this->actingAs($this->manager)
            ->postJson(route('admin.credit-card.mcc-category-maps.rebuild', $this->shinhan->id))
            ->assertOk()
            ->assertJsonPath('data.can_manage', true);

        $data = $this->actingAs($this->manager)
            ->getJson(route('credit-cards.api.mcc-maps.template', $this->shinhan->id))
            ->assertOk()->json('data');

        $giaoDuc = collect($data['groups'])->firstWhere('mccs.0.mcc', '8211');
        $this->assertNotNull($giaoDuc);
        $this->assertSame('Trường tiểu học, trung học', $giaoDuc['mccs'][0]['description']);
        // Dòng hồ sơ chưa ghép được ⇒ Admin thấy trong mục cần xử lý.
        $this->assertContains('Thú cưng', array_column($data['unresolved'], 'row'));
        // Danh mục sắp theo tên (bỏ dấu).
        $names = array_column($data['groups'], 'name');
        $sorted = $names;
        usort($sorted, fn ($a, $b) => strcmp(mb_strtolower(Str::ascii($a)), mb_strtolower(Str::ascii($b))));
        $this->assertSame($sorted, $names);

        $other = (int) Category::query()->system()->where('slug', 'chi-tieu-khac')->value('id');
        $this->actingAs($this->manager)->postJson(route('admin.credit-card.mcc-category-maps.store'), [
            'policy_template_id' => $this->shinhan->id, 'mcc' => '0742', 'category_id' => $other, 'note' => 'Thú y',
        ])->assertOk()->assertJsonPath('message', 'Đã lưu ánh xạ MCC 0742.');

        $map = PolicyMccCategoryMap::query()->where('mcc', '0742')->firstOrFail();
        $this->assertSame(PolicyMccCategoryMap::SOURCE_ADMIN, $map->source);
        $this->assertTrue($map->is_primary);

        $this->actingAs($this->manager)->deleteJson(route('admin.credit-card.mcc-category-maps.destroy', $map->id))->assertOk();
        $this->assertNull(PolicyMccCategoryMap::query()->find($map->id));
    }

    #[Test]
    public function admin_view_edit_and_clone_pages_all_show_the_mapping_block(): void
    {
        $block = 'data-testid="mcc-category-map"';
        $mapUrl = str_replace('/', '\/', route('credit-cards.api.mcc-maps.template', $this->shinhan->id));
        // Endpoint ghi của Admin (nằm trong @js ⇒ so đoạn đặc trưng, không phụ thuộc cách mã hoá).
        $storeUrl = 'mcc-category-maps';

        // Xem + Sửa: có khối, Admin sửa được (có endpoint ghi).
        foreach (['admin.credit-card-policies.show', 'admin.credit-card-policies.edit'] as $route) {
            $this->actingAs($this->manager)->get(route($route, $this->shinhan->id))
                ->assertOk()->assertSee($block, false)->assertSee($mapUrl, false)->assertSee($storeUrl, false);
        }

        // Clone: có khối của chính sách GỐC nhưng chỉ xem (không có endpoint ghi) + ghi chú.
        $this->actingAs($this->manager)->get(route('admin.credit-card.system-policies.clone', $this->shinhan->id))
            ->assertOk()->assertSee($block, false)->assertSee($mapUrl, false)
            ->assertDontSee($storeUrl, false)
            ->assertSee('Đây là ánh xạ của chính sách gốc');
    }

    #[Test]
    public function cloning_a_system_policy_copies_its_mcc_mapping(): void
    {
        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);
        $sourceRows = PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)->count();
        $this->assertGreaterThan(0, $sourceRows);

        $clone = app(PolicyCloneService::class)->cloneSystemPolicy($this->shinhan, 'Shinhan Supreme - Copy');

        $copied = PolicyMccCategoryMap::query()->where('policy_template_id', $clone->id)->get();
        $this->assertCount($sourceRows, $copied);
        // Bản clone không có hồ sơ MCC ⇒ dòng chép là dòng admin, "Sinh lại" không xoá.
        $this->assertSame([PolicyMccCategoryMap::SOURCE_ADMIN], $copied->pluck('source')->unique()->values()->all());
        $this->assertSame($sourceRows, PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)->count(), 'Nguồn giữ nguyên.');
    }

    #[Test]
    public function manager_saves_a_whole_category_editing_adding_and_removing_rows(): void
    {
        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);
        $giaoDuc = (int) Category::query()->system()->where('slug', 'giao-duc-hoc-phi')->value('id');
        $row8211 = PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)
            ->where('category_id', $giaoDuc)->where('mcc', '8211')->firstOrFail();
        MccCode::create(['mcc' => '8220', 'description_vi' => 'Đại học', 'verification_status' => 'verified']);
        $url = route('admin.credit-card.mcc-category-maps.sync-category', [$this->shinhan->id, $giaoDuc]);

        // Sửa ghi chú dòng cũ + thêm dòng mới; lưu một lần.
        $this->actingAs($this->manager)->putJson($url, ['rows' => [
            ['id' => $row8211->id, 'mcc' => '8211', 'note' => 'Học phí phổ thông', 'is_primary' => true],
            ['id' => null, 'mcc' => '8220', 'note' => null, 'is_primary' => true],
        ]])->assertOk()->assertJsonPath('data.can_manage', true);

        $rows = PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)->where('category_id', $giaoDuc)->orderBy('mcc')->get();
        $this->assertSame(['8211', '8220'], $rows->pluck('mcc')->all());
        $this->assertSame('Học phí phổ thông', $rows[0]->note);
        $this->assertSame(PolicyMccCategoryMap::SOURCE_ADMIN, $rows[0]->source, 'Dòng đã sửa ⇒ dòng admin.');
        $this->assertTrue($rows[1]->is_primary);

        // Bỏ 8211 khỏi danh sách ⇒ xoá; sinh lại từ hồ sơ không làm mất dòng admin 8220.
        $this->actingAs($this->manager)->putJson($url, ['rows' => [['id' => $rows[1]->id, 'mcc' => '8220', 'is_primary' => true]]])->assertOk();
        $this->assertSame(['8220'], PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)->where('category_id', $giaoDuc)->pluck('mcc')->all());
        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);
        $this->assertTrue(PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)
            ->where('category_id', $giaoDuc)->where('mcc', '8220')->exists());
        PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)->where('category_id', $giaoDuc)->where('mcc', '8211')->delete();

        // Mã sai / trùng ⇒ 422, không ghi gì.
        $this->actingAs($this->manager)->putJson($url, ['rows' => [['mcc' => '82x0'], ['mcc' => '8220'], ['mcc' => '8220']]])
            ->assertUnprocessable();
        $this->assertSame(1, PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)->where('category_id', $giaoDuc)->count());

        // Người không có quyền quản lý ⇒ 403.
        $this->actingAs($this->viewer)->putJson($url, ['rows' => []])->assertForbidden();
    }

    #[Test]
    public function regular_user_can_read_but_not_write(): void
    {
        $user = User::factory()->create();
        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);

        $this->actingAs($user)
            ->getJson(route('credit-cards.api.mcc-maps.template', $this->shinhan->id))
            ->assertOk()
            ->assertJsonPath('data.can_manage', false)
            ->assertJsonMissingPath('data.unresolved')
            ->assertJsonMissingPath('data.category_options');

        foreach ([$user, $this->viewer] as $who) {
            $this->actingAs($who)
                ->postJson(route('admin.credit-card.mcc-category-maps.rebuild', $this->shinhan->id))
                ->assertForbidden();
            $this->actingAs($who)->postJson(route('admin.credit-card.mcc-category-maps.store'), [
                'policy_template_id' => $this->shinhan->id, 'mcc' => '8211', 'category_id' => 1,
            ])->assertForbidden();
        }
    }

    #[Test]
    public function card_endpoint_returns_the_map_of_the_cards_policy_and_hides_other_users_cards(): void
    {
        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);
        $owner = User::factory()->create();
        $card = $this->makeUserCard($owner->id);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $this->shinhan, CarbonImmutable::parse('2026-09-01'));

        $this->actingAs($owner)->getJson(route('credit-cards.api.mcc-maps.card', $card->id))
            ->assertOk()
            ->assertJsonPath('data.template.id', $this->shinhan->id)
            ->assertJsonPath('data.can_manage', false);

        $this->actingAs(User::factory()->create())->getJson(route('credit-cards.api.mcc-maps.card', $card->id))
            ->assertUnprocessable() // quy ước chung của API thẻ (UserCardService::findOwned)
            ->assertJsonMissingPath('data');
    }

    #[Test]
    public function invalid_mcc_or_category_outside_the_policy_is_rejected(): void
    {
        $this->actingAs($this->manager)->postJson(route('admin.credit-card.mcc-category-maps.store'), [
            'policy_template_id' => $this->shinhan->id, 'mcc' => '82a1', 'category_id' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('mcc');

        $foreign = (int) Category::query()->system()->whereNotIn('id', app(PolicyMccCategoryMapPresenter::class)
            ->categoryOptions($this->shinhan)->pluck('id'))->value('id');
        $this->actingAs($this->manager)->postJson(route('admin.credit-card.mcc-category-maps.store'), [
            'policy_template_id' => $this->shinhan->id, 'mcc' => '8211', 'category_id' => $foreign,
        ])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }
}
