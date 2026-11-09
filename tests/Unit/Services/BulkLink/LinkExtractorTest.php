<?php

namespace Tests\Unit\Services\BulkLink;

use App\Services\BulkLink\LinkExtractor;
use PHPUnit\Framework\TestCase;

class LinkExtractorTest extends TestCase
{
    private function urls(string $text): array
    {
        return array_column((new LinkExtractor)->extract($text), 'url');
    }

    public function test_extracts_links_in_order_with_exact_positions(): void
    {
        $text = 'A https://vn.shp.ee/abc B http://lazada.vn/x?y=1 C';
        $found = (new LinkExtractor)->extract($text);

        $this->assertSame(['https://vn.shp.ee/abc', 'http://lazada.vn/x?y=1'], array_column($found, 'url'));

        foreach ($found as $f) {
            $this->assertSame($f['url'], substr($text, $f['start'], $f['length']));
        }
    }

    public function test_trailing_punctuation_is_not_part_of_the_link(): void
    {
        $this->assertSame(['https://s.shopee.vn/AbC'], $this->urls('Xem https://s.shopee.vn/AbC.'));
        $this->assertSame(['https://s.shopee.vn/AbC'], $this->urls('(https://s.shopee.vn/AbC)'));
        $this->assertSame(['https://s.shopee.vn/AbC'], $this->urls('Link: https://s.shopee.vn/AbC, giá tốt!'));
        $this->assertSame(['https://s.shopee.vn/AbC'], $this->urls('mua https://s.shopee.vn/AbC?!'));
    }

    public function test_link_stops_at_vietnamese_letters_emoji_and_quotes(): void
    {
        $this->assertSame(['https://vn.shp.ee/x1'], $this->urls('https://vn.shp.ee/x1👉 mua ngay'));
        $this->assertSame(['https://vn.shp.ee/x1'], $this->urls('"https://vn.shp.ee/x1"'));
        $this->assertSame(['https://vn.shp.ee/x1'], $this->urls('https://vn.shp.ee/x1đẹp quá'));
    }

    public function test_balanced_parentheses_inside_a_link_are_kept(): void
    {
        $this->assertSame(['https://shopee.vn/Ao-(Mau-1)'], $this->urls('xem https://shopee.vn/Ao-(Mau-1) nhé'));
    }

    public function test_bare_scheme_and_plain_text_are_ignored(): void
    {
        $this->assertSame([], $this->urls('https:// không phải link, shopee.vn cũng không có http'));
        $this->assertSame([], $this->urls(''));
    }
}
