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
        $this->user = User::factory()->create(['wallet_balance' => 10000]);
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
    public function rules_put_longer_keywords_first_and_follow_user_changes(): void
    {
        $this->service->save($this->user->id, 'highlands', $this->shopping->id);
        $this->service->remove($this->user->id, 'kfc');

        $rules = $this->service->rules($this->user->id);
        $keys = array_column($rules, 'key');
        $byKey = array_column($rules, 'category_id', 'key');

        $this->assertSame($this->shopping->id, $byKey['highlands']);
        $this->assertNotContains('kfc', $keys);
        $this->assertSame($this->food->id, $byKey['shopeefood']);
        $this->assertLessThan(array_search('phuc long', $keys, true), array_search('the coffee house', $keys, true));
        $lengths = array_map('strlen', $keys);
        $sorted = $lengths;
        rsort($sorted);
        $this->assertSame($sorted, $lengths, 'Từ khóa dài phải đứng trước.');
    }

    private function extractWith(string $kind, string $modelText): array
    {
        config(['services.gemini.api_key' => 'k']);
        $this->makeUserCard($this->user->id, ['name' => 'VP Cake']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $modelText]]]]],
        ])]);

        $file = $kind === 'image' ? UploadedFile::fake()->image('a.jpg') : UploadedFile::fake()->create('a.wav', 40, 'audio/wav');

        return $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.ai-extract'), ['file' => $file])
            ->assertOk()->json('data');
    }

    #[Test]
    public function for_images_the_shop_name_is_matched_on_the_server_and_overrides_the_ai_category(): void
    {
        $this->service->save($this->user->id, 'quán cô ba', $this->shopping->id);

        $rows = $this->extractWith('image', implode("
", [
            '2026-11-06|50000|VP Cake|Siêu thị|HIGHLANDS COFFEE 123',   // hệ thống: Ẩm thực, AI nói Siêu thị
            '2026-11-06|60000|VP Cake|Ẩm thực|Quán Cô Ba - Q1',          // riêng: Siêu thị, AI nói Ẩm thực
            '2026-11-06|70000|VP Cake|Ẩm thực|Cửa hàng lạ',              // không khớp ⇒ giữ AI
            '2026-11-06|80000|VP Cake|Siêu thị|',                        // không có cửa hàng ⇒ giữ AI
            '2026-11-06|90000|VP Cake|Ẩm thực',                          // chỉ 4 cột vẫn đọc được
        ]));

        $this->assertSame([$this->food->id, $this->shopping->id, $this->food->id, $this->shopping->id, $this->food->id], array_column($rows, 'category_id'));
    }

    #[Test]
    public function matching_is_at_the_start_of_a_word_and_the_longest_keyword_wins(): void
    {
        $rows = $this->extractWith('image', implode("
", [
            '2026-11-06|1000|VP Cake|Ẩm thực|SHOPEEFOOD VN',  // "shopeefood" (Ẩm thực) thắng "shopee"
            '2026-11-06|2000|VP Cake|Siêu thị|Dispatch Co',   // "spa" nằm GIỮA từ ⇒ không khớp
            '2026-11-06|3000|VP Cake|Siêu thị|ZaloPay*KFCWEB',  // tên dính liền: "kfc" khớp đầu từ
        ]));

        $this->assertSame($this->food->id, $rows[0]['category_id']);
        $this->assertSame($this->shopping->id, $rows[1]['category_id']);
        $this->assertSame($this->food->id, $rows[2]['category_id']);
    }

    #[Test]
    public function a_disabled_keyword_is_not_applied(): void
    {
        $this->service->remove($this->user->id, 'highlands');

        $rows = $this->extractWith('image', '2026-11-06|50000|VP Cake|Siêu thị|Highlands Coffee');

        $this->assertSame($this->shopping->id, $rows[0]['category_id'], 'Giữ danh mục AI chọn.');
    }

    #[Test]
    public function voice_input_does_not_use_keywords_and_keeps_the_four_column_prompt(): void
    {
        $rows = $this->extractWith('audio', '2026-11-06|50000|VP Cake|Siêu thị|Highlands');

        $this->assertSame($this->shopping->id, $rows[0]['category_id']);

        Http::assertSent(fn ($r): bool => str_contains($r['contents'][0]['parts'][0]['text'], 'đúng dạng: ngày|số tiền|thẻ|danh mục (không')
            && ! str_contains($r['contents'][0]['parts'][0]['text'], 'cửa hàng'));
    }

    #[Test]
    public function the_image_prompt_asks_for_a_shop_column_but_never_sends_the_keyword_list(): void
    {
        $this->service->save($this->user->id, 'tu khoa rieng rat dac biet', $this->food->id);

        $this->extractWith('image', '2026-11-06|1000|VP Cake|Ẩm thực|x');

        Http::assertSent(function ($r): bool {
            $body = (string) $r['contents'][0]['parts'][0]['text'];

            return str_contains($body, 'ngày|số tiền|thẻ|danh mục|cửa hàng')
                && ! str_contains($body, 'highlands')
                && ! str_contains($body, 'tu khoa rieng rat dac biet');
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
