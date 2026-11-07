<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryKeyword;
use App\Models\User;
use App\Services\CreditCard\CategoryKeywordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Từ khóa → danh mục: bộ mặc định của hệ thống + ghi đè của người dùng + gợi ý cho AI.
 */
class CategoryKeywordTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private CategoryKeywordService $service;

    private User $user;

    private Category $food;

    private Category $shopping;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->service = app(CategoryKeywordService::class);
        $this->user = User::factory()->create();
        $this->food = $this->makeSystemCategory(['name' => 'Ẩm thực', 'slug' => 'am-thuc-an-uong']);
        $this->shopping = $this->makeSystemCategory(['name' => 'Siêu thị', 'slug' => 'sieu-thi-tien-loi']);
    }

    private function find(array $state, string $keyword): ?array
    {
        foreach ($state['keywords'] as $row) {
            if ($row['keyword'] === $keyword) {
                return $row;
            }
        }

        return null;
    }

    #[Test]
    public function system_defaults_load_for_categories_that_exist_and_skip_the_rest(): void
    {
        $state = $this->service->state($this->user->id);

        $this->assertSame($this->food->id, $this->find($state, 'highlands')['category_id']);
        $this->assertSame('system', $this->find($state, 'highlands')['source']);
        $this->assertSame($this->shopping->id, $this->find($state, 'winmart')['category_id']);
        $this->assertNull($this->find($state, 'petrolimex'), 'Danh mục xăng dầu chưa có ⇒ bỏ nhóm đó, không lỗi.');
        $this->assertFalse($state['has_changes']);
    }

    #[Test]
    public function a_user_can_add_a_custom_keyword_and_change_a_system_one(): void
    {
        $this->service->save($this->user->id, '  Quán   Cô Ba ', $this->food->id);
        $this->service->save($this->user->id, 'highlands', $this->shopping->id);

        $state = $this->service->state($this->user->id);

        $custom = $this->find($state, 'Quán Cô Ba');
        $this->assertSame('custom', $custom['source']);
        $this->assertSame($this->food->id, $custom['category_id']);

        $changed = $this->find($state, 'highlands');
        $this->assertSame('changed', $changed['source']);
        $this->assertSame($this->shopping->id, $changed['category_id']);
        $this->assertSame($this->food->id, $changed['default_category_id']);
        $this->assertTrue($state['has_changes']);
    }

    #[Test]
    public function removing_a_system_keyword_disables_it_and_restore_brings_it_back(): void
    {
        $this->service->remove($this->user->id, 'highlands');

        $state = $this->service->state($this->user->id);
        $this->assertNull($this->find($state, 'highlands'));
        $this->assertSame('highlands', $state['disabled'][0]['keyword']);

        $this->service->restore($this->user->id, 'Highlands');

        $state = $this->service->state($this->user->id);
        $this->assertSame('system', $this->find($state, 'highlands')['source']);
        $this->assertSame([], $state['disabled']);
    }

    #[Test]
    public function removing_a_custom_keyword_deletes_it(): void
    {
        $this->service->save($this->user->id, 'quán cô ba', $this->food->id);
        $this->service->remove($this->user->id, 'quán cô ba');

        $this->assertNull($this->find($this->service->state($this->user->id), 'quán cô ba'));
        $this->assertSame(0, CategoryKeyword::query()->count());
    }

    #[Test]
    public function setting_a_system_keyword_back_to_its_default_category_drops_the_override(): void
    {
        $this->service->save($this->user->id, 'highlands', $this->shopping->id);
        $this->service->save($this->user->id, 'highlands', $this->food->id);

        $this->assertSame(0, CategoryKeyword::query()->count());
    }

    #[Test]
    public function reset_removes_every_override_of_this_user_only(): void
    {
        $other = User::factory()->create();
        $this->service->save($this->user->id, 'quán cô ba', $this->food->id);
        $this->service->remove($this->user->id, 'winmart');
        $this->service->save($other->id, 'quán chú tư', $this->food->id);

        $this->assertSame(2, $this->service->reset($this->user->id));

        $this->assertFalse($this->service->state($this->user->id)['has_changes']);
        $this->assertTrue($this->service->state($other->id)['has_changes']);
        $this->assertNull($this->find($this->service->state($other->id), 'quán cô ba'));
    }

    #[Test]
    public function keywords_match_regardless_of_case_accents_and_spacing(): void
    {
        $this->service->save($this->user->id, 'Phúc Long', $this->shopping->id);

        $this->assertSame($this->shopping->id, $this->find($this->service->state($this->user->id), 'Phúc Long')['category_id']);
        $this->assertSame(1, CategoryKeyword::query()->count());

        $this->service->save($this->user->id, 'phuc  long', $this->food->id); // trùng key + trả về mặc định
        $this->assertSame(0, CategoryKeyword::query()->count());
    }

    #[Test]
    public function invalid_input_is_rejected(): void
    {
        $other = User::factory()->create();
        $foreign = $this->makeUserCategory($other->id);

        foreach ([[' a ', $this->food->id], [str_repeat('x', 61), $this->food->id], ['abc', $foreign->id], ['abc', 999999]] as [$kw, $cat]) {
            try {
                $this->service->save($this->user->id, $kw, $cat);
                $this->fail('Phải từ chối: '.$kw);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, CategoryKeyword::query()->count());
    }

    #[Test]
    public function a_keyword_pointing_at_a_deleted_or_disabled_own_category_falls_back_cleanly(): void
    {
        $mine = $this->makeUserCategory($this->user->id, ['name' => 'Của tôi']);
        $this->service->save($this->user->id, 'highlands', $mine->id);
        $this->service->save($this->user->id, 'quán cô ba', $mine->id);

        $mine->update(['is_active' => false]);

        $state = $this->service->state($this->user->id);
        $this->assertSame($this->food->id, $this->find($state, 'highlands')['category_id'], 'Từ khóa hệ thống về mặc định.');
        $this->assertSame('system', $this->find($state, 'highlands')['source']);
        $this->assertNull($this->find($state, 'quán cô ba'), 'Từ khóa riêng tự bị bỏ qua.');
    }

    #[Test]
    public function the_prompt_hint_groups_keywords_by_category_and_respects_user_changes(): void
    {
        $this->service->save($this->user->id, 'highlands', $this->shopping->id);
        $this->service->remove($this->user->id, 'kfc');

        $groups = $this->service->forPrompt($this->user->id);

        $this->assertContains('highlands', $groups['Siêu thị']);
        $this->assertNotContains('highlands', $groups['Ẩm thực']);
        $this->assertNotContains('kfc', $groups['Ẩm thực']);
        $this->assertContains('winmart', $groups['Siêu thị']);
    }

    #[Test]
    public function the_ai_request_carries_the_users_keyword_rules(): void
    {
        config(['services.gemini.api_key' => 'k']);
        $this->makeUserCard($this->user->id, ['name' => 'VP Cake']);
        $this->service->save($this->user->id, 'quán cô ba', $this->food->id);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '2026-11-06|1000|VP Cake|Ẩm thực']]]]],
        ])]);

        $this->actingAs($this->user)->postJson(
            route('credit-cards.api.transactions.ai-extract'),
            ['file' => UploadedFile::fake()->image('a.jpg')],
        )->assertOk()->assertJsonPath('data.0.category_id', $this->food->id);

        Http::assertSent(function ($r): bool {
            $body = (string) $r->body();

            return str_contains($body, 'Quy tắc từ khóa')
                && str_contains($body, 'quán cô ba')
                && str_contains($body, '=> Ẩm thực');
        });
    }

    // ---- API + trang -----------------------------------------------------

    #[Test]
    public function the_api_supports_the_full_flow_and_is_scoped_to_the_logged_in_user(): void
    {
        $other = User::factory()->create();

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.category-keywords.store'), ['keyword' => 'quán cô ba', 'category_id' => $this->food->id])
            ->assertOk()->assertJsonPath('data.has_changes', true);

        $this->actingAs($this->user)
            ->deleteJson(route('credit-cards.api.category-keywords.destroy'), ['keyword' => 'highlands'])
            ->assertOk()->assertJsonPath('data.disabled.0.keyword', 'highlands');

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.category-keywords.restore'), ['keyword' => 'highlands'])
            ->assertOk()->assertJsonCount(0, 'data.disabled');

        $this->actingAs($other)->getJson(route('credit-cards.api.category-keywords.index'))
            ->assertOk()->assertJsonPath('data.has_changes', false);

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.category-keywords.reset'))
            ->assertOk()->assertJsonPath('data.has_changes', false);

        $this->assertSame(0, CategoryKeyword::query()->count());
    }

    #[Test]
    public function the_api_validates_and_requires_login(): void
    {
        $this->postJson(route('credit-cards.api.category-keywords.store'), [])->assertUnauthorized();

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.category-keywords.store'), ['keyword' => '', 'category_id' => $this->food->id])
            ->assertStatus(422);

        $other = User::factory()->create();
        $foreign = $this->makeUserCategory($other->id);

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.category-keywords.store'), ['keyword' => 'abc', 'category_id' => $foreign->id])
            ->assertStatus(422);
    }

    #[Test]
    public function the_page_renders_and_is_linked_from_the_categories_page(): void
    {
        $this->actingAs($this->user)->get(route('credit-cards.category-keywords'))
            ->assertOk()
            ->assertSee('data-testid="category-keywords-page"', false)
            ->assertSee('highlands');

        $this->actingAs($this->user)->get(route('credit-cards.categories'))
            ->assertOk()
            ->assertSee('data-testid="category-keywords-link"', false);
    }
}
