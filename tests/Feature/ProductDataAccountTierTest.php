<?php

namespace Tests\Feature;

use App\Services\ProductDataService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductDataAccountTierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.addlivetag.base_url' => 'https://data.addlivetag.com',
            'services.addlivetag.api_key' => 'TEST_KEY',
            'services.addlivetag.shopee_base_rate' => 2.5,
            'services.addlivetag.shopee_fashion_rate' => 7,
            'services.addlivetag.shopee_cap' => 40000,
        ]);
    }

    private function fakeProduct(array $info): array
    {
        Http::fake(['data.addlivetag.com/*' => Http::response(['status' => 'success', 'productInfo' => $info + [
            'itemId' => 1, 'productName' => 'SP', 'sellerRatePercent' => 2, 'sellerComFinal' => 6900, 'sellerRate' => 0.02,
        ]])]);

        return app(ProductDataService::class)->getByUrl('https://shopee.vn/product/1/1');
    }

    public function test_general_category_uses_account_base_rate_instead_of_proxy_tier(): void
    {
        // Proxy báo 4%, tài khoản mình thực nhận 2,5% (Điện thoại & phụ kiện).
        $r = $this->fakeProduct(['price' => 360000, 'catIds' => [100013, 100071], 'shopeeRatePercent' => 4, 'shopeeRate' => 0.04, 'shopeeComFinal' => 14400, 'commission' => 21300]);

        $this->assertSame(0.025, $r['shopee_commission_rate']);
        $this->assertEquals(2.5, $r['shopee_rate_percent']);
        $this->assertSame(9000, $r['shopee_commission']);
        $this->assertSame(15900, $r['commission']);
        $this->assertEquals(4, $r['api_shopee_rate_percent']);
        $this->assertFalse($r['is_fashion']);
    }

    public function test_fashion_keeps_seven_percent_and_cap_applies(): void
    {
        $r = $this->fakeProduct(['price' => 1407000, 'catIds' => [100017, 100102], 'shopeeRatePercent' => 8, 'shopeeRate' => 0.08, 'shopeeComFinal' => 40000, 'commission' => 46900]);

        $this->assertSame(0.07, $r['shopee_commission_rate']);
        $this->assertSame(40000, $r['shopee_commission']);
        $this->assertTrue($r['is_fashion']);
    }

    public function test_sports_is_seven_percent_but_not_fashion(): void
    {
        $r = $this->fakeProduct(['price' => 127228, 'catIds' => [100637, 100728, 101327], 'shopeeRatePercent' => 7, 'shopeeRate' => 0.07, 'shopeeComFinal' => 8906, 'commission' => 13995]);

        $this->assertSame(0.07, $r['shopee_commission_rate']);
        $this->assertFalse($r['is_fashion']);
    }

    public function test_zero_rate_category_is_left_untouched(): void
    {
        $r = $this->fakeProduct(['price' => 100000, 'catIds' => [100013], 'shopeeRatePercent' => 0, 'shopeeRate' => 0, 'shopeeComFinal' => 0, 'commission' => 6900]);
        $this->assertSame(0, $r['shopee_commission']);
    }

    public function test_unknown_category_keeps_api_numbers(): void
    {
        $r = $this->fakeProduct(['price' => 100000, 'catIds' => [], 'shopeeRatePercent' => 4, 'shopeeRate' => 0.04, 'shopeeComFinal' => 4000, 'commission' => 10900]);
        $this->assertSame(0.04, $r['shopee_commission_rate']);
        $this->assertSame(10900, $r['commission']);
    }
}
