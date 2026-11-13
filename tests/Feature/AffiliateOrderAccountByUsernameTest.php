<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AffiliateOrderItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\AddLiveTag\ConversionsClient;
use App\Services\AddLiveTag\ShopeeApiSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Một API key AddLiveTag lấy đơn của nhiều Affiliate ID: mỗi dòng đơn có trường `affiliate` (tên tài khoản
 * Shopee). Đơn được gắn nhãn theo tên đó (khớp "Tên tài khoản Shopee" của ID), kể cả sửa nhãn sai cũ.
 * Chỉ là nhãn thống kê: không đổi người dùng, cashback hay ví.
 */
class AffiliateOrderAccountByUsernameTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.addlivetag.api_key' => 'SYSTEM-KEY', 'services.shopeefood.cookie' => null]);
        Setting::set('affiliate.direct.shopee_affiliate_id', '111');

        $this->alice = User::factory()->create(['username' => 'alice123', 'wallet_balance' => 0, 'total_earned' => 0]);
    }

    private function account(string $name, string $affiliateId, ?string $username): AffiliateAccount
    {
        $account = AffiliateAccount::create(['platform' => 'shopee', 'name' => $name, 'external_id' => $affiliateId, 'is_active' => true]);
        $account->syncPlatforms(AffiliateAccount::MANAGED);
        $account->forceFill(['shopee_username' => $username])->save();

        return $account->fresh();
    }

    private function row(string $orderSn, string $affiliate, string $itemId = '111222333'): array
    {
        return [
            'order_sn' => $orderSn, 'checkout_id' => 'CO-'.$orderSn,
            'purchase_time' => '2026-11-10 10:26:12', 'complete_time' => '2026-11-11 08:00:00', 'click_time' => '2026-11-10 09:00:00',
            'item_url' => 'https://addlivetag.com/product/?item_id='.$itemId, 'item_name' => 'SP '.$itemId,
            'price' => 100000, 'qty' => 1, 'order_value' => 100000, 'commission' => 10000, 'mcn_fee' => 0,
            'sub_id1' => 'alice123', 'status_code' => 'completed', 'commission_status' => 'Đã chốt',
            'affiliate' => $affiliate,
        ];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function stub(array $rows): void
    {
        $this->app->instance(ConversionsClient::class, new class($rows) extends ConversionsClient
        {
            public function __construct(private readonly array $rows) {}

            public function withApiKey(string $apiKey): static
            {
                return new static($this->rows);
            }

            public function fetch(?string $from = null, ?string $to = null, ?string $orderId = null, int $page = 1, ?int $pageSizeOverride = null): array
            {
                return ['items' => $this->rows, 'truncated' => false, 'pages_fetched' => 1];
            }
        });
    }

    public function test_rows_are_labelled_by_affiliate_username_of_the_row(): void
    {
        $main = $this->account('Hoantienaff', '111', 'nguyenthimyaff');
        $second = $this->account('duyvinaaff', '222', 'DuyVinaAff');

        $this->stub([
            $this->row('ORDER-MAIN', 'nguyenthimyaff'),
            $this->row('ORDER-DUY', 'duyvinaaff', '444'),
            $this->row('ORDER-DUY', 'duyvinaaff', '555'),
            $this->row('ORDER-UNKNOWN', 'someoneelse'),
        ]);

        app(ShopeeApiSyncService::class)->runAll();

        $label = fn (string $order) => AffiliateOrderItem::where('order_id', $order)->pluck('affiliate_account_id')->unique()->values()->all();
        $this->assertSame([$main->id], $label('ORDER-MAIN'));
        $this->assertSame([$second->id], $label('ORDER-DUY'), 'khớp tên không phân biệt hoa thường, đủ 2 sản phẩm');
        $this->assertSame([$main->id], $label('ORDER-UNKNOWN'), 'tên lạ: gắn theo ID của API key như cũ');
        $this->assertSame(2, AffiliateOrderItem::where('order_id', 'ORDER-DUY')->where('user_id', $this->alice->id)->count(), 'người dùng không đổi');
    }

    public function test_wrong_old_label_is_corrected_on_resync_without_touching_money(): void
    {
        $main = $this->account('Hoantienaff', '111', null);
        $second = $this->account('duyvinaaff', '222', null);
        $this->stub([$this->row('ORDER-DUY', 'duyvinaaff')]);

        app(ShopeeApiSyncService::class)->runAll();
        $item = AffiliateOrderItem::where('order_id', 'ORDER-DUY')->firstOrFail();
        $this->assertSame($main->id, $item->affiliate_account_id, 'chưa nhập tên: nhãn theo API key (hành vi cũ)');
        $before = $item->only(['user_id', 'cashback_amount', 'total_product_commission', 'updated_at']);
        $balance = $this->alice->fresh()->wallet_balance;

        $second->forceFill(['shopee_username' => 'duyvinaaff'])->save();
        app(ShopeeApiSyncService::class)->runAll();

        $item->refresh();
        $this->assertSame($second->id, $item->affiliate_account_id, 'đồng bộ lại thì sửa nhãn sai');
        $this->assertEquals($before, $item->only(['user_id', 'cashback_amount', 'total_product_commission', 'updated_at']));
        $this->assertEquals($balance, $this->alice->fresh()->wallet_balance);
    }

    public function test_admin_saves_unique_shopee_username(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $main = $this->account('Hoantienaff', '111', 'nguyenthimyaff');
        $second = $this->account('duyvinaaff', '222', null);
        $form = ['name' => 'duyvinaaff', 'is_active' => 1];

        $this->actingAs($admin)->put(route('admin.affiliate-accounts.update', $second), $form + ['shopee_username' => 'NguyenThiMyAff'])
            ->assertSessionHasErrors('shopee_username');
        $this->actingAs($admin)->put(route('admin.affiliate-accounts.update', $second), $form + ['shopee_username' => 'duy vina'])
            ->assertSessionHasErrors('shopee_username');

        $this->actingAs($admin)->put(route('admin.affiliate-accounts.update', $second), $form + ['shopee_username' => ' duyvinaaff '])
            ->assertSessionHasNoErrors();
        $this->assertSame('duyvinaaff', $second->fresh()->shopee_username);

        $this->actingAs($admin)->get(route('admin.affiliate-accounts.index'))->assertOk()
            ->assertSee('data-testid="affiliate-account-'.$second->id.'-username"', false)
            ->assertSee('duyvinaaff');

        $this->actingAs($admin)->put(route('admin.affiliate-accounts.update', $second), $form + ['shopee_username' => ''])->assertSessionHasNoErrors();
        $this->assertNull($second->fresh()->shopee_username);
        $this->assertSame('nguyenthimyaff', $main->fresh()->shopee_username);
    }
}
