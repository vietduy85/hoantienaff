<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryKeyword;
use App\Services\CreditCard\Ai\GeminiTransactionExtractor;
use App\Support\CreditCard\DefaultCategoryKeywords;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Từ khóa → danh mục cho việc đọc ẢNH bằng AI (server đối chiếu với tên cửa hàng AI đọc được).
 *
 * Hai lớp: BỘ MẶC ĐỊNH của hệ thống (`DefaultCategoryKeywords`, trong code) và phần
 * GHI ĐÈ của từng người dùng (bảng `credit_card_category_keywords`):
 *   - thêm từ khóa riêng;
 *   - đổi danh mục của từ khóa hệ thống;
 *   - tắt từ khóa hệ thống (dòng `category_id = NULL`).
 * "Đặt lại theo hệ thống" = xóa mọi dòng ghi đè của người dùng đó.
 *
 * Mọi thao tác scope theo `$userId`; danh mục đích phải thuộc danh mục người đó được
 * dùng (`Category::selectableBy`). Danh mục riêng bị xóa/tắt thì từ khóa trỏ tới nó
 * tự bị bỏ qua (không lỗi, không gợi ý cho AI).
 */
class CategoryKeywordService
{
    public const MAX_CUSTOM = 200;

    public static function keyOf(string $keyword): string
    {
        return Str::lower(Str::ascii(trim((string) preg_replace('/\s+/u', ' ', $keyword))));
    }

    /**
     * @return array{
     *   keywords: list<array{keyword: string, category_id: int, category_name: string, source: string, default_category_id: ?int}>,
     *   disabled: list<array{keyword: string, category_name: string}>,
     *   has_changes: bool
     * }
     */
    public function state(int $userId): array
    {
        $categories = $this->selectable($userId);
        $defaults = $this->defaults();
        $overrides = CategoryKeyword::query()->where('owner_user_id', $userId)->get()->keyBy('keyword_key');

        $keywords = [];
        $disabled = [];

        foreach ($defaults as $key => $d) {
            $override = $overrides->get($key);

            if ($override === null) {
                $keywords[$key] = $this->row($d['keyword'], $d['category_id'], $categories, 'system', null);

                continue;
            }

            if ($override->category_id === null) {
                $disabled[] = ['keyword' => $d['keyword'], 'category_name' => $categories[$d['category_id']] ?? ''];

                continue;
            }

            // Danh mục đã chọn không còn dùng được (vd. danh mục riêng bị xóa) ⇒ về mặc định.
            $keywords[$key] = isset($categories[$override->category_id])
                ? $this->row($override->keyword, $override->category_id, $categories, 'changed', $d['category_id'])
                : $this->row($d['keyword'], $d['category_id'], $categories, 'system', null);
        }

        foreach ($overrides as $key => $override) {
            if (isset($defaults[$key]) || $override->category_id === null || ! isset($categories[$override->category_id])) {
                continue;
            }

            $keywords[$key] = $this->row($override->keyword, $override->category_id, $categories, 'custom', null);
        }

        $list = array_values($keywords);
        usort($list, fn (array $a, array $b): int => [$a['category_name'], $a['keyword']] <=> [$b['category_name'], $b['keyword']]);

        return ['keywords' => $list, 'disabled' => $disabled, 'has_changes' => $overrides->isNotEmpty()];
    }

    /**
     * Quy tắc đối chiếu cho việc đọc ẢNH: từ khóa (đã chuẩn hóa để so khớp) → id danh mục,
     * từ khóa dài/cụ thể xếp trước ("shopeefood" thắng "shopee"). Server tự đối chiếu với
     * "cửa hàng" AI đọc được — danh sách này KHÔNG gửi lên AI nên không tốn token.
     *
     * @return list<array{key: string, category_id: int}>
     */
    public function rules(int $userId): array
    {
        $rules = [];

        foreach ($this->state($userId)['keywords'] as $row) {
            $key = GeminiTransactionExtractor::normalizeForMatch($row['keyword']);

            if ($key !== '') {
                $rules[] = ['key' => $key, 'category_id' => $row['category_id']];
            }
        }

        usort($rules, fn (array $x, array $y): int => [strlen($y['key']), $x['key']] <=> [strlen($x['key']), $y['key']]);

        return $rules;
    }

    /**
     * Thêm từ khóa riêng hoặc đổi danh mục của một từ khóa (kể cả của hệ thống).
     * Đặt đúng danh mục mặc định của từ khóa hệ thống thì chỉ là bỏ ghi đè.
     */
    public function save(int $userId, string $keyword, int $categoryId): void
    {
        $keyword = trim((string) preg_replace('/\s+/u', ' ', $keyword));
        $key = self::keyOf($keyword);

        if (mb_strlen($keyword) < 2 || mb_strlen($keyword) > 60 || $key === '') {
            throw new InvalidArgumentException('Từ khóa cần từ 2 đến 60 ký tự.');
        }

        if (! isset($this->selectable($userId)[$categoryId])) {
            throw new InvalidArgumentException('Danh mục không hợp lệ hoặc bạn không được sử dụng.');
        }

        $default = $this->defaults()[$key] ?? null;
        $existing = CategoryKeyword::query()->where('owner_user_id', $userId)->where('keyword_key', $key)->first();

        if ($default !== null && $default['category_id'] === $categoryId) {
            $existing?->delete();

            return;
        }

        if ($existing === null && $default === null
            && CategoryKeyword::query()->where('owner_user_id', $userId)->whereNotNull('category_id')->count() >= self::MAX_CUSTOM) {
            throw new InvalidArgumentException('Bạn đã đạt tối đa '.self::MAX_CUSTOM.' từ khóa riêng.');
        }

        CategoryKeyword::query()->updateOrCreate(
            ['owner_user_id' => $userId, 'keyword_key' => $key],
            ['keyword' => $keyword, 'category_id' => $categoryId],
        );
    }

    /** Xóa từ khóa riêng; với từ khóa hệ thống thì TẮT nó cho người dùng này. */
    public function remove(int $userId, string $keyword): void
    {
        $key = self::keyOf($keyword);

        if (isset($this->defaults()[$key])) {
            CategoryKeyword::query()->updateOrCreate(
                ['owner_user_id' => $userId, 'keyword_key' => $key],
                ['keyword' => trim($keyword), 'category_id' => null],
            );

            return;
        }

        CategoryKeyword::query()->where('owner_user_id', $userId)->where('keyword_key', $key)->delete();
    }

    /** Khôi phục MỘT từ khóa hệ thống về mặc định (bật lại / bỏ thay đổi). */
    public function restore(int $userId, string $keyword): void
    {
        CategoryKeyword::query()->where('owner_user_id', $userId)->where('keyword_key', self::keyOf($keyword))->delete();
    }

    /** Đặt lại TẤT CẢ về bộ của hệ thống: xóa mọi ghi đè của người dùng này. */
    public function reset(int $userId): int
    {
        return (int) CategoryKeyword::query()->where('owner_user_id', $userId)->delete();
    }

    /**
     * Bộ mặc định đã gắn với danh mục hệ thống đang bật. Từ khóa trùng key giữa hai
     * nhóm thì nhóm đứng trước thắng (xác định, không phụ thuộc thứ tự DB).
     *
     * @return array<string, array{keyword: string, category_id: int}>
     */
    private function defaults(): array
    {
        $ids = Category::query()->system()->active()->pluck('id', 'slug');
        $out = [];

        foreach (DefaultCategoryKeywords::all() as $slug => $words) {
            if (! isset($ids[$slug])) {
                continue;
            }

            foreach ($words as $word) {
                $out[self::keyOf($word)] ??= ['keyword' => $word, 'category_id' => (int) $ids[$slug]];
            }
        }

        return $out;
    }

    /** @return array<int, string> id => tên của danh mục người dùng được dùng */
    private function selectable(int $userId): array
    {
        return Category::query()->selectableBy($userId)->orderBy('sort_order')->orderBy('name')
            ->pluck('name', 'id')->mapWithKeys(fn ($name, $id): array => [(int) $id => (string) $name])->all();
    }

    /** @param array<int, string> $categories */
    private function row(string $keyword, int $categoryId, array $categories, string $source, ?int $defaultCategoryId): array
    {
        return [
            'keyword' => $keyword,
            'category_id' => $categoryId,
            'category_name' => $categories[$categoryId] ?? '',
            'source' => $source,
            'default_category_id' => $defaultCategoryId,
        ];
    }
}
