<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\Transaction;
use App\Models\User;
use App\Services\CreditCard\CardRecommendationService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\PolicyMccProfileService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Lựa chọn thẻ → Gợi ý thẻ" chọn theo mã MCC: MCC ⇒ danh mục mặc định, rồi mỗi thẻ quy
 * MCC về danh mục theo bảng ánh xạ của chính sách (sinh từ hồ sơ MCC): MCC loại trừ ⇒
 * "Chi tiêu không hoàn tiền" (0đ); MCC ngoài bảng ⇒ "Chi tiêu khác" (mức cơ bản).
 */
class RecommendationByMccTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    private int $cardId;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        CarbonImmutable::setTestNow('2026-11-17 10:00:00');

        app(CreditCardSeeder::class)->run();
        $this->user = User::factory()->create();
        $shinhan = PolicyTemplate::query()->system()->where('slug', 'shinhan-supreme-visa')->firstOrFail();
        $tmdt = Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', 'san-thuong-mai-dien-tu')->firstOrFail();

        MccCode::create(['mcc' => '5262', 'description_vi' => 'Sàn TMĐT', 'default_category_id' => $tmdt->id]);
        MccCode::create(['mcc' => '5399', 'description_vi' => 'Hàng tổng hợp', 'default_category_id' => $tmdt->id]);
        MccCode::create(['mcc' => '6011', 'description_vi' => 'Rút tiền ATM']);

        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $shinhan->id,
            'name' => 'Shinhan Supreme (test)',
            'included' => [
                ['category_name' => 'Thương mại điện tử', 'codes' => ['5262']],
                ['category_name' => 'Giao dịch khác', 'codes' => []],
            ],
            'excluded' => [['category_name' => 'Rút tiền mặt', 'codes' => ['6011']]],
        ]);
        app(PolicyMccCategoryMapBuilder::class)->build($shinhan, write: true);

        // Mục tiêu chi tiêu 20 triệu ⇒ gợi ý tính theo bậc cao nhất.
        $card = $this->makeUserCard($this->user->id, ['name' => 'Shinhan Supreme', 'desired_spend' => 20000000]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $shinhan, CarbonImmutable::parse('2026-11-01'));
        $this->cardId = (int) $card->id;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function mcc_alone_uses_its_default_category(): void
    {
        $row = $this->myCard(['amount' => 1000000, 'mcc' => '5262']);

        $this->assertNull($row['mcc_verdict']);
        $this->assertSame('12.000', $row['cashback_percent']);
    }

    #[Test]
    public function mcc_outside_the_card_groups_drops_to_the_base_rate(): void
    {
        $response = $this->recommend(['amount' => 1000000, 'mcc' => '5399']);
        $row = collect($response->json('data.my_cards'))->firstWhere('card_id', $this->cardId);

        $this->assertSame(CardRecommendationService::MCC_OUTSIDE, $row['mcc_verdict']);
        $this->assertSame('0.300', $row['cashback_percent']);
        $this->assertSame('5399', $response->json('data.scenario.mcc'));
    }

    #[Test]
    public function excluded_mcc_gets_no_cashback(): void
    {
        $tmdt = Category::query()->where('slug', 'san-thuong-mai-dien-tu')->value('id');
        // Vẫn hiện trong danh sách, kèm lý do, để người dùng biết vì sao không nên quẹt.
        $row = $this->myCard(['amount' => 1000000, 'mcc' => '6011', 'category_id' => $tmdt]);

        $this->assertSame(CardRecommendationService::MCC_EXCLUDED, $row['mcc_verdict']);
        $this->assertSame('0.00', $row['cashback']);
        $this->assertFalse($row['eligible']);
        // Hồ sơ ghi "Rút tiền mặt" (không hoàn tiền) ⇒ "Chi tiêu không hoàn tiền".
        $this->assertSame(Transaction::REASON_NO_CASHBACK_CATEGORY, $row['reason']);
    }

    #[Test]
    public function mcc_without_default_category_falls_back_to_the_base_rate(): void
    {
        MccCode::create(['mcc' => '7399', 'description_vi' => 'Dịch vụ kinh doanh khác']);

        $response = $this->recommend(['amount' => 1000000, 'mcc' => '7399'])->assertOk();
        $row = collect($response->json('data.my_cards'))->firstWhere('card_id', $this->cardId);

        $this->assertSame('Chi tiêu khác', $response->json('data.scenario.category_name'));
        // Thẻ duy nhất chỉ còn mức "còn lại" 0,3% ⇒ chế độ tỷ lệ thấp vẫn hiện thẻ.
        $this->assertNotNull($row);
        $this->assertSame('0.300', $row['cashback_percent']);
    }

    #[Test]
    public function category_sent_with_an_mcc_is_ignored(): void
    {
        $food = Category::query()->where('slug', 'am-thuc-an-uong')->value('id');

        $response = $this->recommend(['amount' => 1000000, 'mcc' => '5262', 'category_id' => $food])->assertOk();

        $this->assertSame('Sàn thương mại điện tử', $response->json('data.scenario.category_name'));
    }

    #[Test]
    public function category_only_requests_still_work(): void
    {
        $tmdt = Category::query()->where('slug', 'san-thuong-mai-dien-tu')->value('id');
        $row = $this->myCard(['amount' => 1000000, 'category_id' => $tmdt]);

        $this->assertNull($row['mcc_verdict']);
        $this->assertSame('12.000', $row['cashback_percent']);
    }

    #[Test]
    public function compare_page_offers_the_mcc_picker(): void
    {
        $this->actingAs($this->user)
            ->get(route('credit-cards.compare'))
            ->assertOk()
            ->assertSee('data-testid="compare-mcc"', false)
            ->assertSee('data-testid="compare-use-mcc"', false)
            ->assertSee(':inert="need.useMcc"', false)
            // Danh sách MCC nhúng qua @js (JSON, ký tự Unicode bị escape) ⇒ chỉ so mã.
            ->assertSee('5262', false);
    }

    #[Test]
    public function user_without_transactions_gets_the_default_quick_categories(): void
    {
        $html = $this->actingAs($this->user)->get(route('credit-cards.compare'))->assertOk()->getContent();

        preg_match('/data-testid="compare-quick-categories">(.*?)<\/div>/s', $html, $chips);
        $labels = array_map(fn ($s) => trim(html_entity_decode(strip_tags($s))), explode('</button>', $chips[1] ?? ''));
        $names = array_values(array_filter(array_map(fn ($l) => trim(preg_replace('/^\S+\s/u', '', $l)), $labels)));

        $this->assertSame(
            // Tên theo seeder (DB live đã rút gọn "Siêu thị", "Di chuyển").
            ['Ẩm thực & Ăn uống', 'Siêu thị & Cửa hàng tiện lợi', 'Shopee', 'Ứng dụng gọi xe & Di chuyển', 'Y tế & Bệnh viện', 'Bảo hiểm'],
            $names,
        );
    }

    private function recommend(array $query)
    {
        return $this->actingAs($this->user)->getJson(route('credit-cards.compare.recommend', $query));
    }

    private function myCard(array $query): array
    {
        $response = $this->recommend($query)->assertOk();
        $row = collect($response->json('data.my_cards'))->firstWhere('card_id', $this->cardId);

        $this->assertNotNull($row, 'Thẻ phải có trong danh sách gợi ý.');

        return $row;
    }
}
