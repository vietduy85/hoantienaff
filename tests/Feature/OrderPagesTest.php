<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['username' => 'buyer1', 'wallet_balance' => 0]);
    }

    private function item(array $overrides = []): AffiliateOrderItem
    {
        return AffiliateOrderItem::create(array_merge([
            'user_id' => $this->user->id,
            'username' => $this->user->username,
            'platform' => 'Shopee',
            'order_id' => 'ORD-A',
            'item_id' => 1,
            'order_status' => 'Đã giao',
            'checkout_id' => 'CHK',
            'shop_name' => '',
            'shop_id' => 1,
            'item_name' => 'Áo khoác gió',
            'model_id' => 0,
            'item_price' => 100000,
            'quantity' => 2,
            'order_amount' => 200000,
            'commission_type' => 'Shopee Comm',
            'shopee_commission_rate' => 10,
            'shopee_commission' => 20000,
            'seller_commission_rate' => 0,
            'total_product_commission' => 20000,
            'order_commission_shopee' => 0,
            'order_commission_seller' => 0,
            'total_order_commission' => 20000,
            'agreed_commission_rate' => 10,
            'net_commission' => 20000,
            'cashback_rate' => 50,
            'cashback_amount' => 9000,
            'affiliate_status' => 'Đang chờ xử lý',
            'ordered_at' => now(),
            'import_batch' => 'test',
        ], $overrides));
    }

    public function test_index_lists_orders_with_product_name_summed_amount_and_month_summary(): void
    {
        $this->item();
        $this->item(['item_id' => 2, 'item_name' => 'Zz phụ kiện', 'order_amount' => 50000, 'cashback_amount' => 1000]);
        $this->item(['order_id' => 'ORD-B', 'affiliate_status' => 'Hoàn thành', 'cashback_amount' => 4000]);

        $response = $this->actingAs($this->user)->get(route('orders.index'));

        $response->assertOk()
            ->assertSee('Áo khoác gió')
            ->assertSee('250.000đ')                 // SUM, không phải MAX
            ->assertSee('data-testid="order-detail-link"', false)
            ->assertViewHas('monthSummary', fn ($s) => $s->orders === 2 && $s->pending == 10000.0 && $s->done == 4000.0);
    }

    public function test_index_does_not_show_other_users_orders(): void
    {
        $other = User::factory()->create();
        $this->item(['user_id' => $other->id, 'order_id' => 'ORD-OTHER']);

        $this->actingAs($this->user)->get(route('orders.index'))
            ->assertOk()
            ->assertDontSee('ORD-OTHER');
    }

    public function test_show_pending_order_shows_expected_cashback_and_progress(): void
    {
        $this->item();

        $this->actingAs($this->user)->get(route('orders.show', 'ORD-A'))
            ->assertOk()
            ->assertSee('Tiền hoàn dự kiến')
            ->assertSee('data-testid="order-progress"', false)
            ->assertSee('200.000đ')
            ->assertSee('18.000đ');               // hoa hồng sau phí = floor(20000 * 0.9)
    }

    public function test_show_completed_and_credited_order_says_money_is_in_wallet(): void
    {
        $item = $this->item(['affiliate_status' => 'Hoàn thành']);
        app(WalletService::class)->creditCashback($item);

        $this->actingAs($this->user)->get(route('orders.show', 'ORD-A'))
            ->assertOk()
            ->assertSee('Đã cộng 9.000đ vào ví');
    }

    public function test_show_credited_amount_includes_linked_adjustment(): void
    {
        $item = $this->item(['affiliate_status' => 'Hoàn thành']);
        $wallet = app(WalletService::class);
        $wallet->creditCashback($item);
        $wallet->adjust($this->user, 3000, \App\Models\WalletTransaction::DIRECTION_CREDIT, 'Bù cashback', null, [
            'affiliate_order_item_id' => $item->id,
        ]);

        $this->actingAs($this->user)->get(route('orders.show', 'ORD-A'))
            ->assertOk()
            ->assertSee('Đã cộng 12.000đ vào ví');
    }

    public function test_show_cancelled_order_has_no_progress(): void
    {
        $this->item(['affiliate_status' => 'Đã hủy']);

        $this->actingAs($this->user)->get(route('orders.show', 'ORD-A'))
            ->assertOk()
            ->assertSee('Đơn đã huỷ nên không có tiền hoàn.')
            ->assertDontSee('data-testid="order-progress"', false);
    }

    public function test_show_other_users_order_is_404(): void
    {
        $other = User::factory()->create();
        $this->item(['user_id' => $other->id]);

        $this->actingAs($this->user)->get(route('orders.show', 'ORD-A'))->assertNotFound();
    }
}
