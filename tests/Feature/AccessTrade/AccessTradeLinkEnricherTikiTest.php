<?php

namespace Tests\Feature\AccessTrade;

use App\Models\LinkRequest;
use App\Services\AccessTrade\AccessTradeCampaignService;
use App\Services\AccessTrade\AccessTradeCommissionEstimateService;
use App\Services\AccessTrade\AccessTradeLinkEnricher;
use App\Services\ProductMetadata\ProductMetadataService;
use Mockery;
use Tests\TestCase;

/**
 * TIKI CREATOR (3% chỉ 3 ngành, trần 42.000đ/đơn) không được ước tính hoàn tiền;
 * campaign khác vẫn ước tính như cũ.
 */
class AccessTradeLinkEnricherTikiTest extends TestCase
{
    private function enricher(string $expectDetailCalls): AccessTradeLinkEnricher
    {
        $metadata = Mockery::mock(ProductMetadataService::class);
        $metadata->shouldReceive('fetch')->andReturn(null);

        $campaigns = Mockery::mock(AccessTradeCampaignService::class);
        $campaigns->shouldReceive('detail')->times((int) $expectDetailCalls)->andReturn([
            'approval' => 'successful',
            'status' => '1',
            'max_commission' => '3%',
            'commission_policy' => 'Hoa hồng 3%',
        ]);

        return new AccessTradeLinkEnricher($metadata, $campaigns, app(AccessTradeCommissionEstimateService::class));
    }

    private function link(): LinkRequest
    {
        $link = new LinkRequest(['product_price' => 2000000]);
        $link->setRawAttributes(['product_price' => 2000000]);

        return $link;
    }

    public function test_tiki_creator_campaign_is_not_estimated(): void
    {
        $link = $this->link();

        $this->enricher('0')->enrich($link, 'https://tiki.vn/p123', '6985318064449073386');

        $this->assertNull($link->getAttribute('user_estimated_cashback'));
        $this->assertNull($link->getAttribute('estimated_cashback'));
    }
}
