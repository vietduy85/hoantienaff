<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\SocialReel;
use App\Models\User;
use App\Services\Social\ReelRefundEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReelRefundEstimatorTest extends TestCase
{
    use RefreshDatabase;

    private function estimator(): ReelRefundEstimator
    {
        return app(ReelRefundEstimator::class);
    }

    public function test_only_platform_commission_is_multiplied(): void
    {
        // Giá 500k, sàn 25k, người bán 25k, x2: sàn 50k -> trần 40k; tổng 65k (13% => 60%); ròng 58.500 => 35.100.
        $this->assertSame(35100, $this->estimator()->estimate(25000, 25000, 500000, 2.0));
    }

    public function test_no_seller_commission_is_capped_at_40k(): void
    {
        // Sàn 25k x2 = 50k -> 40k; tổng 40k (8% => 50%); ròng 36.000 => 18.000.
        $this->assertSame(18000, $this->estimator()->estimate(25000, 0, 500000, 2.0));
    }

    public function test_below_cap_and_tier_recomputed_on_new_total(): void
    {
        // Giá 1.000.000, sàn 10k, người bán 50k, x3: sàn 30k; tổng 80k (8% => 50%); ròng 72.000 => 36.000.
        $this->assertSame(36000, $this->estimator()->estimate(10000, 50000, 1000000, 3.0));
        // Giá 100k, sàn 5k, người bán 10k, x2: tổng 20k (20% => 60%); ròng 18.000 => 10.800.
        $this->assertSame(10800, $this->estimator()->estimate(5000, 10000, 100000, 2.0));
        // Bậc 70% khi tổng mới >= 52% giá: giá 50k, sàn 10k x3 = 30k, người bán 0 (60%) => ròng 27.000 => 18.900.
        $this->assertSame(18900, $this->estimator()->estimate(10000, 0, 50000, 3.0));
    }

    public function test_decimal_multiplier_has_no_float_drift(): void
    {
        // 25.000 x 1,2 = 30.000 đúng; tổng 30.000/1.000.000 = 3% => 50%; ròng 27.000 => 13.500.
        $this->assertSame(13500, $this->estimator()->estimate(25000, 0, 1000000, 1.2));
    }

    private function link(array $overrides = []): LinkRequest
    {
        $user = User::factory()->create();

        return LinkRequest::create(array_merge([
            'user_id' => $user->id,
            'original_url' => 'https://shopee.vn/product/1/2',
            'platform' => 'Shopee',
            'affiliate_url' => 'https://s.shopee.vn/abc',
            'status' => 'completed',
            'product_price' => 500000,
            'shopee_commission' => 25000,
            'seller_commission' => 25000,
            'estimated_cashback' => 50000,
        ], $overrides));
    }

    public function test_for_link_returns_null_when_data_or_multiplier_missing(): void
    {
        $e = $this->estimator();

        $this->assertSame(35100, $e->forLink($this->link(), 2.0));
        $this->assertNull($e->forLink($this->link(), null));
        $this->assertNull($e->forLink($this->link(), 0.0));
        $this->assertNull($e->forLink($this->link(['shopee_commission' => null]), 2.0));
        $this->assertNull($e->forLink($this->link(['product_price' => 0]), 2.0));
        $this->assertNull($e->forLink($this->link(['platform' => 'Lazada']), 2.0));
    }

    /**
     * Hoa hồng sàn = 0 là dữ liệu THẬT (Shopee báo 0%, chỉ có hoa hồng người bán), không phải thiếu:
     * khuyến mãi nhân vào 0 nên ước tính Facebook bằng đúng link Shopee thường.
     * Số liệu của link #5389 (16/11): giá 41.000, sàn 0, người bán 2.050, link Shopee ≈ 922đ.
     */
    public function test_zero_platform_commission_estimates_the_same_as_the_normal_link(): void
    {
        $link = $this->link(['product_price' => 41000, 'shopee_commission' => 0, 'seller_commission' => 2050, 'estimated_cashback' => 2050]);
        $normal = (int) app(\App\Services\CashbackCalculator::class)->calculate(2050, 41000)['user_estimated_cashback'];

        $this->assertSame(922, $normal);
        $this->assertSame($normal, $this->estimator()->forLink($link, 3.0));
    }

    public function test_for_link_derives_seller_from_total_when_missing(): void
    {
        $this->assertSame(35100, $this->estimator()->forLink($this->link(['seller_commission' => null]), 2.0));
    }

    public function test_preview_endpoint_returns_server_estimate_even_without_reel(): void
    {
        config(['services.meta.reels_enabled' => true]);
        Setting::set(Setting::REEL_MULTIPLIER_FACEBOOK, '2');
        $link = $this->link();

        $this->actingAs($link->user)->getJson(route('link-requests.reel-preview', [$link, 'platform' => SocialReel::FACEBOOK]))
            ->assertOk()
            ->assertJson(['estimate' => 35100]);

        // Instagram chưa cấu hình hệ số => không có ước tính.
        $this->actingAs($link->user)->getJson(route('link-requests.reel-preview', [$link, 'platform' => SocialReel::INSTAGRAM]))
            ->assertOk()
            ->assertJson(['estimate' => null]);
    }
}
