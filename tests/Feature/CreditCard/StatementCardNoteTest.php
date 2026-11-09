<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Ghi chú riêng của THẺ (chung mọi kỳ): số TK thanh toán, mật khẩu sao kê…
 *
 * Có thể chứa thông tin nhạy cảm ⇒ lưu mã hoá, chỉ chủ thẻ đọc/sửa được, và sửa ghi
 * chú không được chạm vào dữ liệu sao kê.
 */
class StatementCardNoteTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
    }

    private function save(int $cardId, ?string $note, ?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->owner)
            ->patchJson(route('credit-cards.api.cards.note.update', $cardId), ['note' => $note]);
    }

    #[Test]
    public function note_is_saved_trimmed_and_stored_encrypted(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->save($card->id, "  TK 0123456789 · mật khẩu 150390  ")
            ->assertOk()
            ->assertJsonPath('data.note', 'TK 0123456789 · mật khẩu 150390');

        $this->assertSame('TK 0123456789 · mật khẩu 150390', UserCard::find($card->id)->private_note);

        // Trong DB KHÔNG có văn bản thô.
        $raw = (string) DB::connection('creditcard')->table('credit_card_user_cards')->where('id', $card->id)->value('private_note');
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('0123456789', $raw);
        $this->assertStringNotContainsString('150390', $raw);
    }

    #[Test]
    public function empty_note_clears_it(): void
    {
        $card = $this->makeUserCard($this->owner->id);
        $this->save($card->id, 'tạm')->assertOk();

        $this->save($card->id, '   ')->assertOk()->assertJsonPath('data.note', null);
        $this->assertNull(UserCard::find($card->id)->private_note);
    }

    #[Test]
    public function note_over_500_characters_is_rejected_and_the_old_note_is_kept(): void
    {
        $card = $this->makeUserCard($this->owner->id);
        $this->save($card->id, 'giữ')->assertOk();

        $this->save($card->id, str_repeat('a', 501))->assertStatus(422)->assertJsonValidationErrors('note');
        $this->assertSame('giữ', UserCard::find($card->id)->private_note);

        $this->save($card->id, str_repeat('a', 500))->assertOk();
    }

    #[Test]
    public function the_note_applies_to_every_period_and_does_not_touch_statements(): void
    {
        $card = $this->makeUserCard($this->owner->id);
        $this->save($card->id, 'dùng chung')->assertOk();

        $this->assertSame(0, CreditCardStatement::count());

        $page = fn () => $this->actingAs($this->owner)->get(route('credit-cards.statements'))->assertOk()->getContent();

        $this->assertStringContainsString('dùng chung', $page());

        // Đổi kỳ xem vẫn thấy cùng ghi chú.
        $options = $this->actingAs($this->owner)->getJson(route('credit-cards.api.statements.index'))
            ->json('data.0.periods');
        $other = collect($options)->firstWhere('is_current', false) ?? $options[0];
        $this->actingAs($this->owner)
            ->get(route('credit-cards.statements', ['period' => [$card->id => $other['period_start']]]))
            ->assertOk()->assertSee('dùng chung');
    }

    #[Test]
    public function note_is_escaped_in_the_page_and_never_shown_to_other_users(): void
    {
        $card = $this->makeUserCard($this->owner->id);
        $this->save($card->id, '<script>alert(1)</script> mật khẩu 777')->assertOk();

        $html = $this->actingAs($this->owner)->get(route('credit-cards.statements'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('data-testid="statements-notes-toggle"', $html);

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get(route('credit-cards.statements'))->assertOk()->assertDontSee('mật khẩu 777');
    }

    #[Test]
    public function another_user_cannot_read_or_change_the_note(): void
    {
        $card = $this->makeUserCard($this->owner->id);
        $this->save($card->id, 'của tôi')->assertOk();

        $this->save($card->id, 'phá', User::factory()->create())->assertForbidden();
        $this->assertSame('của tôi', UserCard::find($card->id)->private_note);

        $this->assertArrayNotHasKey('private_note', UserCard::find($card->id)->toArray());
    }

    #[Test]
    public function guests_are_rejected(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->patchJson(route('credit-cards.api.cards.note.update', $card->id), ['note' => 'x'])->assertUnauthorized();
    }
}
