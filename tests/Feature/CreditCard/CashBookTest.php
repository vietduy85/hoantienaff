<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CashCategory;
use App\Models\CreditCard\CashEntry;
use App\Models\CreditCard\Transaction;
use App\Models\User;
use App\Services\CreditCard\CashBookService;
use App\Services\CreditCard\CreditCardUserSettingService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Sổ thu chi: khoản thu/chi KHÔNG qua thẻ, tổng theo tháng, công tắc bật theo người dùng.
 */
class CashBookTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private CashBookService $book;

    private User $user;

    private int $food;

    private int $salary;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->book = app(CashBookService::class);
        $this->user = User::factory()->create();
        $this->food = (int) CashCategory::query()->where('slug', 'an-uong')->value('id');
        $this->salary = (int) CashCategory::query()->where('slug', 'luong')->value('id');
    }

    private function add(string $type, string $amount, string $date, ?int $category = null, ?User $user = null): CashEntry
    {
        return $this->book->create(($user ?? $this->user)->id, [
            'type' => $type, 'amount' => $amount, 'entry_date' => $date, 'category_id' => $category,
        ]);
    }

    #[Test]
    public function default_categories_are_seeded_for_both_kinds(): void
    {
        $cats = $this->book->categories();

        $this->assertContains('Ăn uống', array_column($cats['expense'], 'name'));
        $this->assertContains('Lương', array_column($cats['income'], 'name'));
    }

    #[Test]
    public function month_totals_use_a_half_open_range_and_exact_decimals(): void
    {
        $this->add('income', '15000000', '2026-11-05', $this->salary);
        $this->add('expense', '120000.50', '2026-11-01', $this->food);
        $this->add('expense', '30000.25', '2026-11-30', $this->food);
        $this->add('expense', '999999', '2026-10-31', $this->food);   // trước tháng
        $this->add('expense', '888888', '2026-12-01', $this->food);   // sau tháng (đầu tháng sau không tính)

        $m = $this->book->month($this->user->id, '2026-11');

        $this->assertSame('15000000.00', $m['income']);
        $this->assertSame('150000.75', $m['expense']);
        $this->assertSame('14849999.25', $m['balance']);
        $this->assertCount(3, $m['entries']);
        $this->assertSame('Ăn uống', $m['by_category']['expense'][0]['name']);
        $this->assertSame('150000.75', $m['by_category']['expense'][0]['total']);
    }

    #[Test]
    public function an_empty_or_uncategorised_month_is_handled(): void
    {
        $this->assertSame('0.00', $this->book->month($this->user->id, '2026-01')['balance']);

        $this->add('expense', '5000', '2026-11-02');
        $this->assertSame('Chưa phân loại', $this->book->month($this->user->id, '2026-11')['by_category']['expense'][0]['name']);
    }

    #[Test]
    public function invalid_input_is_rejected(): void
    {
        foreach ([
            ['type' => 'transfer', 'amount' => '1000', 'entry_date' => '2026-11-01'],
            ['type' => 'expense', 'amount' => '0', 'entry_date' => '2026-11-01'],
            ['type' => 'expense', 'amount' => '-5', 'entry_date' => '2026-11-01'],
            ['type' => 'expense', 'amount' => 'abc', 'entry_date' => '2026-11-01'],
            ['type' => 'expense', 'amount' => '1000000000000', 'entry_date' => '2026-11-01'],
            ['type' => 'expense', 'amount' => '1000', 'entry_date' => '2026-02-31'],
            ['type' => 'expense', 'amount' => '1000', 'entry_date' => ''],
            // danh mục thu dùng cho khoản chi
            ['type' => 'expense', 'amount' => '1000', 'entry_date' => '2026-11-01', 'category_id' => $this->salary],
        ] as $bad) {
            try {
                $this->book->create($this->user->id, $bad);
                $this->fail('Phải từ chối: '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, CashEntry::query()->count());
    }

    #[Test]
    public function a_user_cannot_touch_another_users_entries(): void
    {
        $other = User::factory()->create();
        $entry = $this->add('expense', '1000', '2026-11-01', null, $other);

        try {
            $this->book->update($this->user->id, $entry->id, ['type' => 'expense', 'amount' => '5', 'entry_date' => '2026-11-01']);
            $this->fail('Không được sửa khoản của người khác.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->book->delete($this->user->id, $entry->id);
            $this->fail('Không được xóa khoản của người khác.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('1000.00', (string) $entry->refresh()->amount);
        $this->assertSame('0.00', $this->book->month($this->user->id, '2026-11')['expense'], 'Khoản của người khác không vào tổng của tôi.');
    }

    #[Test]
    public function update_and_delete_work_for_the_owner(): void
    {
        $entry = $this->add('expense', '1000', '2026-11-01', $this->food);

        $this->book->update($this->user->id, $entry->id, ['type' => 'income', 'amount' => '2500', 'entry_date' => '2026-11-03', 'category_id' => $this->salary]);
        $m = $this->book->month($this->user->id, '2026-11');
        $this->assertSame('2500.00', $m['income']);
        $this->assertSame('0.00', $m['expense']);

        $this->book->delete($this->user->id, $entry->id);
        $this->assertSame('0.00', $this->book->month($this->user->id, '2026-11')['income']);
    }

    #[Test]
    public function cash_entries_never_touch_card_transactions(): void
    {
        $before = Transaction::query()->count();
        $this->add('expense', '1000', '2026-11-01');

        $this->assertSame($before, Transaction::query()->count());
    }

    /** @return list<string> href của các tab chính (thanh menu module), theo thứ tự hiển thị */
    private function mainTabHrefs(string $html): array
    {
        preg_match_all('/<a href="([^"]+)"[^>]*class="nav-item"/', $html, $m);

        return $m[1];
    }

    #[Test]
    public function the_tab_is_off_by_default_and_the_page_redirects_to_its_own_settings_menu(): void
    {
        $settings = app(CreditCardUserSettingService::class);
        $this->assertFalse($settings->cashBookEnabledFor($this->user->id));

        $this->actingAs($this->user)->get(route('credit-cards.cash-book'))
            ->assertRedirect(route('credit-cards.cash-book.settings'));

        $html = $this->actingAs($this->user)->get(route('credit-cards.cash-book.settings'))
            ->assertOk()->assertSee('data-testid="cash-book-toggle"', false)
            ->assertSee('Bật / Tắt Sổ thu chi')
            ->assertSee('Ghi thu chi ngoài thẻ (tiền mặt, chuyển khoản)')
            ->assertSee('data-testid="cc-settings-item-cash-book-settings"', false)
            ->getContent();

        $this->assertNotContains(route('credit-cards.cash-book'), $this->mainTabHrefs($html), 'Tắt ⇒ không có tab Sổ thu chi.');

        // Công tắc KHÔNG nằm chung trang Đơn vị tiền.
        $this->actingAs($this->user)->get(route('credit-cards.settings'))
            ->assertOk()->assertDontSee('data-testid="cash-book-toggle"', false);
    }

    #[Test]
    public function enabling_shows_the_tab_between_overview_and_statements(): void
    {
        $this->actingAs($this->user)
            ->patchJson(route('credit-cards.api.settings.cash-book.update'), ['enabled' => true])
            ->assertOk()->assertJsonPath('data.cash_book_enabled', true);

        $html = $this->actingAs($this->user)->get(route('credit-cards.cash-book'))
            ->assertOk()->assertSee('data-testid="cash-book-page"', false)
            ->assertSee('Ghi thu chi ngoài thẻ (tiền mặt, chuyển khoản)')
            ->getContent();

        $hrefs = $this->mainTabHrefs($html);
        $this->assertSame(
            [route('credit-cards.index'), route('credit-cards.cash-book'), route('credit-cards.statements')],
            array_slice($hrefs, 0, 3),
            'Thứ tự tab: Tổng quan → Sổ thu chi → Sao kê.',
        );

        $this->actingAs($this->user)
            ->patchJson(route('credit-cards.api.settings.cash-book.update'), ['enabled' => false])->assertOk();
        $off = $this->actingAs($this->user)->get(route('credit-cards.cash-book.settings'))->getContent();
        $this->assertNotContains(route('credit-cards.cash-book'), $this->mainTabHrefs($off));
    }

    #[Test]
    public function the_api_creates_edits_and_deletes_and_returns_the_month_state(): void
    {
        $this->actingAs($this->user);

        $id = $this->postJson(route('credit-cards.api.cash-book.store'), [
            'type' => 'expense', 'amount' => '250000', 'entry_date' => '2026-11-04', 'category_id' => $this->food, 'month' => '2026-11',
        ])->assertOk()->assertJsonPath('data.expense', '250000.00')->json('data.entries.0.id');

        $this->patchJson(route('credit-cards.api.cash-book.update', ['entry' => $id]), [
            'type' => 'expense', 'amount' => '300000', 'entry_date' => '2026-11-04', 'month' => '2026-11',
        ])->assertOk()->assertJsonPath('data.expense', '300000.00');

        $this->postJson(route('credit-cards.api.cash-book.store'), ['type' => 'expense', 'amount' => '0', 'entry_date' => '2026-11-04'])
            ->assertStatus(422);

        $this->deleteJson(route('credit-cards.api.cash-book.destroy', ['entry' => $id]), ['month' => '2026-11'])
            ->assertOk()->assertJsonPath('data.expense', '0.00');

        $this->getJson(route('credit-cards.api.cash-book.month', ['month' => '2026-11']))->assertOk()->assertJsonPath('data.month', '2026-11');
    }

    #[Test]
    public function the_api_cannot_edit_or_delete_another_users_entry(): void
    {
        $other = User::factory()->create();
        $entry = $this->add('expense', '1000', '2026-11-01', null, $other);

        $this->actingAs($this->user)
            ->patchJson(route('credit-cards.api.cash-book.update', ['entry' => $entry->id]), ['type' => 'expense', 'amount' => '5', 'entry_date' => '2026-11-01'])
            ->assertStatus(422);
        $this->actingAs($this->user)
            ->deleteJson(route('credit-cards.api.cash-book.destroy', ['entry' => $entry->id]))
            ->assertStatus(404);

        $this->assertSame('1000.00', (string) $entry->refresh()->amount);
    }

    #[Test]
    public function the_mobile_overview_has_quick_links_to_settings_and_to_the_cash_book_only_when_enabled(): void
    {
        // Mobile ẩn dải menu module ở Tổng quan, nên lối tắt ở đây là đường duy nhất sang hai trang này.
        $off = $this->actingAs($this->user)->get(route('credit-cards.index'))->assertOk()
            ->assertSee('data-testid="quick-settings"', false)
            ->assertDontSee('data-testid="quick-cash-book"', false);

        app(CreditCardUserSettingService::class)->updateCashBookEnabled($this->user->id, true);

        $this->actingAs($this->user)->get(route('credit-cards.index'))->assertOk()
            ->assertSee('data-testid="quick-cash-book"', false)
            ->assertSee('href="'.route('credit-cards.cash-book').'"', false);
    }

    #[Test]
    public function the_cash_book_page_has_a_visible_add_button_in_the_page_head(): void
    {
        app(CreditCardUserSettingService::class)->updateCashBookEnabled($this->user->id, true);

        $this->actingAs($this->user)->get(route('credit-cards.cash-book'))->assertOk()
            ->assertSee('data-testid="cash-open-form"', false)
            ->assertSee('data-testid="add-cash-entry-button"', false);
    }
}
