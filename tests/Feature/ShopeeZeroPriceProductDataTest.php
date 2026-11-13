<?php

namespace Tests\Feature;

use App\Models\AffiliateCache;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\ProductDataService;
use App\Services\UrlResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * API product-data đôi khi trả bản dự phòng (dataSource=db) có price=0 nhưng vẫn có hoa hồng.
 * CashbackCalculator không tính được khi giá = 0 nên tiền hoàn ước tính thành 0; trước đây dữ liệu
 * đó còn bị ghi vào affiliate_cache, khiến mọi link của sản phẩm trong ngày đều "chưa ước lượng được".
 */
class ShopeeZeroPriceProductDataTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://shopee.vn/product/96471767/28671185848';
    private const ITEM_ID = 28671185848;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('affiliate.dashboard.strategy', 'direct');
        Setting::set('affiliate.direct.shopee_affiliate_id', '17342330566');

        $this->mock(UrlResolverService::class, function ($mock) {
            $mock->shouldReceive('resolve')->andReturn(self::URL);
            $mock->shouldReceive('isShopeeLanding')->andReturn(true);
        });
    }

    private function payload(int $price): array
    {
        return [
            'success' => true,
            'item_id' => self::ITEM_ID,
            'shop_id' => 96471767,
            'product_name' => 'Combo 2 Túi Gạo ST25',
            'product_price' => $price,
            'commission' => 26775,
            'seller_commission' => 18900,
            'shopee_commission' => 7875,
            'rating' => 4.88,
            'product_image' => 'https://example.test/img.jpg',
            'product_link' => self::URL,
            'shop_name' => 'Gạo Ơi',
            'sales' => 0,
            'is_xtra' => true,
            'data_source' => $price > 0 ? 'api' : 'db',
        ];
    }

    private function seedCache(string $date, int $price, int $userCashback): void
    {
        AffiliateCache::create([
            'item_id' => self::ITEM_ID,
            'platform' => 'Shopee',
            'cache_date' => $date,
            'shop_id' => 96471767,
            'product_name' => 'Combo 2 Túi Gạo ST25',
            'product_price' => $price,
            'estimated_cashback' => 26775,
            'user_estimated_cashback' => $userCashback,
            'cashback_rate' => 0.5,
            'data_source' => $price > 0 ? 'api' : 'db',
        ]);
    }

    private function createLink(): LinkRequest
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/link-requests', ['original_url' => self::URL])
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        return LinkRequest::latest('id')->firstOrFail();
    }

    public function test_zero_price_product_data_shows_on_link_but_is_not_cached(): void
    {
        $this->mock(ProductDataService::class, function ($mock) {
            $mock->shouldReceive('getByUrl')->once()->andReturn($this->payload(0));
        });

        $link = $this->createLink();

        // Link hiện ngay sản phẩm + 0đ (UI dừng chờ vì đã có product_name)...
        $this->assertNotNull($link->affiliate_url);
        $this->assertSame('Combo 2 Túi Gạo ST25', $link->product_name);
        $this->assertEquals(0, (float) $link->user_estimated_cashback);
        // ...nhưng không ghi cache, để lần tạo link sau gọi lại API.
        $this->assertSame(0, AffiliateCache::where('item_id', self::ITEM_ID)->count());
    }

    public function test_zero_price_cache_row_is_ignored_and_refreshed(): void
    {
        $this->seedCache(now('Asia/Ho_Chi_Minh')->toDateString(), 0, 0);

        $this->mock(ProductDataService::class, function ($mock) {
            $mock->shouldReceive('getByUrl')->once()->andReturn($this->payload(332000));
        });

        // Response trả ngay không được mang số 0 của dòng cache hỏng (UI sẽ chờ dữ liệu thật).
        $this->actingAs(User::factory()->create())
            ->postJson('/link-requests', ['original_url' => self::URL])
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('product_price', null)
            ->assertJsonPath('user_estimated_cashback', null);

        $link = LinkRequest::latest('id')->firstOrFail();

        $this->assertEquals(332000, $link->product_price);
        $this->assertGreaterThan(0, (float) $link->user_estimated_cashback);
        $this->assertEquals(332000, AffiliateCache::where('item_id', self::ITEM_ID)
            ->whereDate('cache_date', now('Asia/Ho_Chi_Minh')->toDateString())->value('product_price'));
    }

    public function test_cache_service_skips_zero_price_rows(): void
    {
        $this->seedCache(now('Asia/Ho_Chi_Minh')->toDateString(), 0, 0);

        $this->assertNull(app(\App\Services\AffiliateCacheService::class)->get(self::ITEM_ID, 'Shopee'));
    }
}
