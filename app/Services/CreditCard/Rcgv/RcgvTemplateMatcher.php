<?php

namespace App\Services\CreditCard\Rcgv;

use App\Models\CreditCard\RcgvPage;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Ghép mẫu chính sách hệ thống ↔ bài thẻ RCGV theo TÊN, chặt: bộ từ khoá (không phân
 * biệt thứ tự, bỏ dấu) phải trùng hẳn với tiêu đề hoặc slug của bài. Không ghép "gần đúng"
 * để tránh gợi ý phí của thẻ khác.
 */
class RcgvTemplateMatcher
{
    private const STOPWORDS = ['the', 'tin', 'dung', 'ngan', 'hang', 'review', 'co', 'nen', 'mo'];

    /** @var Collection<int, RcgvPage>|null */
    private ?Collection $pages = null;

    /** @var array<string, list<RcgvPage>>|null */
    private ?array $index = null;

    public static function key(string $name): string
    {
        $s = Str::lower(Str::ascii($name));
        $s = (string) preg_replace('/[^a-z0-9+]+/', ' ', $s);
        $s = str_replace(['cash back', 'master card', 'world elite', '2 in 1'], ['cashback', 'mastercard', 'worldelite', '2in1'], $s);
        $tokens = array_values(array_unique(array_filter(
            explode(' ', $s),
            fn ($t) => $t !== '' && ! in_array($t, self::STOPWORDS, true)
        )));
        sort($tokens);

        return implode(' ', $tokens);
    }

    /** @return Collection<int, RcgvPage> bài thẻ đã quét có dữ liệu */
    public function cardPages(): Collection
    {
        return $this->pages ??= RcgvPage::query()
            ->where('kind', RcgvPage::KIND_CARD)
            ->whereIn('status', [RcgvPage::STATUS_NEW, RcgvPage::STATUS_CHANGED, RcgvPage::STATUS_UNCHANGED, RcgvPage::STATUS_APPLIED])
            ->whereNotNull('parsed')
            ->get();
    }

    /** @return list<RcgvPage> */
    public function match(string $templateName): array
    {
        if ($this->index === null) {
            $this->index = [];
            foreach ($this->cardPages() as $page) {
                $keys = array_unique(array_filter([
                    self::key((string) $page->title),
                    self::key(str_replace('-', ' ', (string) $page->slug)),
                ]));
                foreach ($keys as $k) {
                    $this->index[$k][$page->id] = $page;
                }
            }
        }

        $key = self::key($templateName);

        return $key === '' ? [] : array_values($this->index[$key] ?? []);
    }
}
