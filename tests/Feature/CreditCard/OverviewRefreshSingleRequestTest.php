<?php

namespace Tests\Feature\CreditCard;

use App\Models\User;
use App\Services\CreditCard\CreditCardTransactionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Sau khi lưu giao dịch, trang Tổng quan làm mới số liệu bằng MỘT request
 * (`credit-cards.api.overview`) thay vì hai request tuần tự. Điều kiện: `meta` của
 * endpoint này phải GIỐNG HỆT `meta.summary` / `meta.card_metrics` của
 * `credit-cards.api.cards.index` (nguồn cũ) — nếu lệch, Tổng quan sẽ hiện số khác trước.
 */
class OverviewRefreshSingleRequestTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        $this->owner = User::factory()->create();
        Carbon::setTestNow('2026-12-03 10:00:00');
        CarbonImmutable::setTestNow('2026-12-03 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function overview_api_meta_matches_the_cards_endpoint_meta_exactly(): void
    {
        $category = $this->makeSystemCategory();
        $other = $this->makeSystemCategory();

        $a = $this->makeUserCard($this->owner->id, ['desired_spend' => 10000000]);
        $this->makePolicyForCard($a, [
            ['min' => 0, 'max' => 4999999, 'cap_period' => 200000],
            ['min' => 5000000, 'max' => null, 'cap_period' => 600000],
        ], [
            ['category_id' => $category->id, 'percent' => '5', 'cap_cat' => 300000, 'quota' => true],
            ['category_id' => $other->id, 'percent' => '1'],
        ]);
        $b = $this->makeUserCard($this->owner->id, ['statement_day' => 1]);
        $this->makePolicyForCard($b, [['min' => 0, 'max' => null]], [['category_id' => $category->id, 'percent' => '2']]);
        $this->makeUserCard($this->owner->id); // thẻ chưa có chính sách

        foreach ([[$a, '1250000', $category], [$a, '800000', $other], [$b, '330000', $category]] as [$card, $amount, $cat]) {
            app(CreditCardTransactionService::class)->create($card, [
                'transaction_date' => '2026-12-02',
                'amount' => $amount,
                'category_id' => $cat->id,
            ]);
        }

        $old = $this->actingAs($this->owner)->getJson(route('credit-cards.api.cards.index'))->assertOk()->json('meta');
        $new = $this->actingAs($this->owner)->getJson(route('credit-cards.api.overview'))->assertOk()->json();

        $this->assertArrayHasKey('data', $new, 'Vẫn phải trả dữ liệu trình bày như trước.');
        $this->assertSame($old['summary'], $new['meta']['summary']);
        $this->assertSame($old['card_metrics'], $new['meta']['card_metrics']);
        $this->assertNotSame('0.00', $new['meta']['summary']['total_spend'], 'Dữ liệu thử phải có chi tiêu để phép so có ý nghĩa.');
    }

    #[Test]
    public function overview_page_refreshes_with_one_request_and_keeps_a_fallback(): void
    {
        $this->makeUserCard($this->owner->id);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        // Gọi overview trước; chỉ khi thiếu `meta` mới gọi endpoint thẻ (server cũ).
        $this->assertStringContainsString('overview?.meta?.summary ? overview : await this.request(this.summary_url)', $html);
    }
}
