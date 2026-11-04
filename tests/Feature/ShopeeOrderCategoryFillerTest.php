<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Services\ShopeeOrderCategoryFiller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeeOrderCategoryFillerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.addlivetag.base_url' => 'https://data.addlivetag.com', 'services.addlivetag.api_key' => 'TEST_KEY']);
    }

    private function row(string $itemId, array $extra = []): AffiliateOrderItem
    {
        return AffiliateOrderItem::factory()->create($extra + [
            'platform' => 'Shopee', 'item_id' => $itemId, 'order_id' => 'O'.uniqid(), 'ordered_at' => now(),
        ]);
    }

    public function test_fills_category_ids_for_all_rows_of_an_item_and_keeps_csv_names(): void
    {
        $a = $this->row('111');
        $b = $this->row('111', ['category_l1' => 'Thời Trang Nữ (CSV)']);
        $c = $this->row('222');
        $d = $this->row('333');

        Http::fake(['data.addlivetag.com/product-data/product-data-batch.php' => Http::response(['status' => 'success', 'products' => [
            ['itemId' => 111, 'status' => 'stale', 'productInfo' => ['catIds' => [100017, 100102], 'catPath' => ['Thời Trang Nữ', 'Chân váy']]],
            ['itemId' => 222, 'status' => 'not_found', 'productInfo' => ['catIds' => []]],
            ['itemId' => 333, 'status' => 'skipped', 'productInfo' => ['catIds' => []]],
        ]])]);

        $report = app(ShopeeOrderCategoryFiller::class)->fill();

        Http::assertSent(fn (Request $r) => $r->hasHeader('X-API-Key', 'TEST_KEY') && count($r['item_ids']) === 3);
        $this->assertSame(['items' => 3, 'filled_items' => 1, 'rows' => 2, 'not_found' => 1, 'pending' => 1], $report);

        $this->assertSame(100017, (int) $a->fresh()->shopee_root_cat_id);
        $this->assertSame(100102, (int) $a->fresh()->shopee_cat_id);
        $this->assertSame('Thời Trang Nữ', $a->fresh()->category_l1);
        $this->assertSame('Chân váy', $a->fresh()->category_l2);
        $this->assertSame('Thời Trang Nữ (CSV)', $b->fresh()->category_l1);

        $this->assertNull($c->fresh()->shopee_root_cat_id);
        $this->assertNotNull($c->fresh()->shopee_category_checked_at);
        $this->assertNull($d->fresh()->shopee_category_checked_at);
    }

    public function test_second_run_only_asks_for_unresolved_items(): void
    {
        $this->row('111', ['shopee_root_cat_id' => 100017]);
        $this->row('222', ['shopee_category_checked_at' => now()]);
        $this->row('333');

        Http::fake(['*' => Http::response(['status' => 'success', 'products' => []])]);
        app(ShopeeOrderCategoryFiller::class)->fill();

        Http::assertSent(fn (Request $r) => $r['item_ids'] === ['333']);
    }
}
