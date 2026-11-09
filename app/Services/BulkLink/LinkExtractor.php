<?php

namespace App\Services\BulkLink;

/**
 * Tách các link http(s) ra khỏi một đoạn văn bản tự do, kèm vị trí để thay lại đúng chỗ.
 *
 * - Chỉ nhận ký tự hợp lệ của URL (ASCII): link đứng sát chữ tiếng Việt, emoji hay dấu
 *   ngoặc kép vẫn được cắt đúng, không nuốt phần chữ phía sau.
 * - Dấu câu cuối câu (. , ; : ! ? ) ]) không thuộc link: "xem https://s.shopee.vn/abc." → bỏ dấu chấm.
 * - Vị trí tính theo BYTE (khớp `substr_replace`), văn bản gốc được giữ nguyên từng ký tự.
 */
final class LinkExtractor
{
    // Dấu `~` trong tập ký tự phải thoát (`\~`) vì `~` cũng là dấu bao của biểu thức.
    private const PATTERN = '~https?://[A-Za-z0-9\-._\~:/?#\[\]@!$&()*+,;=%]+~i';

    /** Ký tự thường dính ở cuối link khi người dùng gõ trong câu văn. */
    private const TRAILING = '.,;:!?)]';

    /**
     * @return list<array{url: string, start: int, length: int}> theo thứ tự xuất hiện
     */
    public function extract(string $text): array
    {
        if (preg_match_all(self::PATTERN, $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $found = [];

        foreach ($matches[0] as [$raw, $offset]) {
            $url = $this->trimTrailing($raw);

            // Chỉ còn "https://" thì không phải link.
            if (preg_match('~^https?://[^/?#]+~i', $url) !== 1) {
                continue;
            }

            $found[] = ['url' => $url, 'start' => (int) $offset, 'length' => strlen($url)];
        }

        return $found;
    }

    private function trimTrailing(string $url): string
    {
        while ($url !== '' && str_contains(self::TRAILING, substr($url, -1))) {
            $last = substr($url, -1);

            // ")" cuối cùng thuộc link nếu link có "(" chưa đóng, VD: .../Ten-(Mau-1)
            if ($last === ')' && substr_count($url, '(') >= substr_count($url, ')')) {
                break;
            }

            $url = substr($url, 0, -1);
        }

        return $url;
    }
}
