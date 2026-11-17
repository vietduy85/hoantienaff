<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Xoá thẻ" trong form Sửa thẻ = ẩn thẻ (soft delete): biến mất khỏi màn hình của
 * user, dữ liệu lịch sử vẫn còn trong DB.
 */
class UserCardHideTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
    }

    #[Test]
    public function owner_can_hide_a_card_and_history_is_kept(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['name' => 'Thẻ cần ẩn']);
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-09-10'));
        $txn = Transaction::create([
            'user_card_id' => $card->id,
            'statement_period_id' => $period->id,
            'category_id' => Category::query()->value('id'),
            'transaction_date' => '2026-09-05',
            'amount' => '100000',
            'source' => Transaction::SOURCE_MANUAL,
        ]);

        $this->actingAs($this->owner)
            ->deleteJson(route('credit-cards.api.cards.hide', $card->id))
            ->assertOk()
            ->assertJsonPath('data.hidden', true);

        $this->assertFalse(UserCard::whereKey($card->id)->exists(), 'Thẻ ẩn không còn trong truy vấn thường.');
        $this->assertTrue(UserCard::withTrashed()->whereKey($card->id)->exists(), 'Không xoá cứng.');
        $this->assertTrue(Transaction::whereKey($txn->id)->exists(), 'Giao dịch vẫn còn.');
    }

    #[Test]
    public function hidden_card_disappears_from_manage_page_and_api_list(): void
    {
        $keep = $this->makeUserCard($this->owner->id, ['name' => 'Thẻ còn dùng']);
        $hide = $this->makeUserCard($this->owner->id, ['name' => 'Thẻ bị ẩn']);

        $this->actingAs($this->owner)->deleteJson(route('credit-cards.api.cards.hide', $hide->id))->assertOk();

        $this->actingAs($this->owner)->get(route('credit-cards.manage'))
            ->assertOk()
            ->assertSee('Thẻ còn dùng')
            ->assertDontSee('Thẻ bị ẩn')
            ->assertSee('data-testid="card-hide-button"', false);

        $ids = collect($this->actingAs($this->owner)->getJson(route('credit-cards.api.cards.index'))->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($keep->id));
        $this->assertFalse($ids->contains($hide->id));

        // Thao tác tiếp trên thẻ đã ẩn ⇒ không tìm thấy.
        $this->actingAs($this->owner)->deleteJson(route('credit-cards.api.cards.hide', $hide->id))->assertNotFound();
    }

    #[Test]
    public function stranger_and_guest_cannot_hide_someone_elses_card(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->deleteJson(route('credit-cards.api.cards.hide', $card->id))->assertUnauthorized();

        $this->actingAs(User::factory()->create())
            ->deleteJson(route('credit-cards.api.cards.hide', $card->id))
            ->assertForbidden();

        $this->assertTrue(UserCard::whereKey($card->id)->exists());
    }
}
