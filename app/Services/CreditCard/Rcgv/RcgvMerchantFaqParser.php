<?php

namespace App\Services\CreditCard\Rcgv;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Str;

/**
 * Đọc mục hỏi đáp "X, Y thuộc MCC nào?" trên https://rcgv.vn/check-mcc/ và tách thành
 * các cặp (thương hiệu, MCC, ghi chú = câu nêu trường hợp đó).
 *
 * Cách tách (cố ý chặt, admin rà lại ở trang "Merchant ↔ MCC"):
 *  - Thương hiệu lấy từ CÂU HỎI (phần trước "thuộc MCC"), tách theo dấu phẩy / "và",
 *    bỏ phần trong ngoặc và chữ thường đứng đầu/cuối ("khách sạn Marriott" ⇒ "Marriott").
 *  - Câu trả lời tách thành mệnh đề theo dấu chấm / chấm phẩy. Mã MCC của một thương hiệu
 *    = các số 4 chữ số trong mệnh đề nhắc đúng tên đó (khớp nguyên từ, bỏ dấu) ⇒
 *    "Grab" không ăn nhầm mã của "GrabFood"/"GrabPay".
 *  - Không mệnh đề nào nhắc tên (vd "Tất cả đều là MCC 5814") ⇒ dùng mệnh đề đầu có mã.
 */
class RcgvMerchantFaqParser
{
    /** @return list<array{question: string, answer: string}> */
    public static function entries(string $html): array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xp = new DOMXPath($dom);

        $out = [];
        foreach ($xp->query('//details') as $details) {
            $q = self::clean((string) $xp->query('.//summary', $details)->item(0)?->textContent);
            $a = self::clean((string) $xp->query('.//p', $details)->item(0)?->textContent);
            if ($a !== '' && preg_match('/thuộc MCC|MCC (nào|mấy|gì)/u', $q) && preg_match('/\b\d{4}\b/', $a)) {
                $out[] = ['question' => $q, 'answer' => $a];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{question: string, answer: string}>  $entries
     * @return list<array{name: string, mcc: string, note: string}>
     */
    public static function mappings(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            $clauses = self::clauses($entry['answer']);
            $brands = self::brands($entry['question']);

            foreach ($clauses as $clause) {
                $ck = self::key($clause);
                // Vị trí các thương hiệu (của câu hỏi này) được nhắc trong mệnh đề.
                $mentions = [];
                foreach ($brands as $brand) {
                    if (preg_match('/(?<![a-z0-9])'.preg_quote(self::key($brand), '/').'(?![a-z0-9])/', $ck, $m, PREG_OFFSET_CAPTURE)) {
                        $mentions[] = [$brand, $m[0][1]];
                    }
                }
                usort($mentions, fn ($a, $b) => $a[1] <=> $b[1]);

                if ($mentions === []) {
                    // "Tất cả đều là MCC 5814": mệnh đề không nhắc tên nào ⇒ áp cho các thương hiệu
                    // chưa có mã nào khác trong câu trả lời này (xử lý sau vòng lặp).
                    continue;
                }

                foreach ($mentions as $i => [$brand, $pos]) {
                    // Đoạn của thương hiệu: từ tên nó tới tên kế tiếp có MÃ xen giữa
                    // ("Thế Giới Di Động và Điện Máy Xanh thường dùng 5732" ⇒ cả hai cùng 5732;
                    //  "ShopeeFood … 5812, GrabFood … 4121" ⇒ tách riêng).
                    $end = strlen($ck);
                    for ($j = $i + 1; $j < count($mentions); $j++) {
                        if (self::codes(substr($ck, $pos, $mentions[$j][1] - $pos)) !== []) {
                            $end = $mentions[$j][1];
                            break;
                        }
                    }
                    $codes = self::codes(substr($ck, $pos, $end - $pos));
                    // Tên đứng SAU mã ("phần lớn dùng MCC 5411: WinMart, Circle K…") ⇒ lấy mã ở phần
                    // đầu mệnh đề, trước tên đầu tiên.
                    if ($codes === []) {
                        $codes = self::codes(substr($ck, 0, $mentions[0][1]));
                    }
                    foreach ($codes as $mcc) {
                        self::add($result, $brand, $mcc, $clause);
                    }
                }
            }

            // Thương hiệu không được nhắc riêng: chỉ nhận mã của mệnh đề "chung" (không nhắc tên nào).
            $covered = array_map(fn ($r) => self::key($r['name']), $result);
            foreach ($brands as $brand) {
                if (in_array(self::key($brand), $covered, true)) {
                    continue;
                }
                foreach ($clauses as $clause) {
                    $mentionsAny = collect($brands)->contains(fn ($b) => str_contains(self::key($clause), self::key($b)));
                    // Chỉ nhận câu nói chung cho cả nhóm ("Tất cả đều là…", "Cả ba hãng…").
                    $general = preg_match('/\b(tat ca|deu|ca ba|ca hai)\b/', self::key($clause)) === 1;
                    if (! $mentionsAny && $general && self::codes(self::key($clause)) !== []) {
                        foreach (self::codes(self::key($clause)) as $mcc) {
                            self::add($result, $brand, $mcc, $clause);
                        }
                        break;
                    }
                }
            }
        }

        return array_values(array_map(fn ($r) => ['name' => $r['name'], 'mcc' => $r['mcc'], 'note' => mb_substr($r['note'], 0, 1000)], $result));
    }

    /** @return list<string> */
    public static function brands(string $question): array
    {
        // Lấy phần câu hỏi chứa tên: phần trước "thuộc MCC" (nếu có nhiều câu hỏi, lấy câu có "thuộc").
        $part = $question;
        foreach (preg_split('/\?\s*/u', $question) as $piece) {
            if (str_contains($piece, 'thuộc')) {
                $part = $piece;
                break;
            }
        }
        $part = (string) preg_replace('/\s*thuộc\s+MCC.*$/u', '', $part);
        $part = (string) preg_replace('/\([^)]*\)/u', '', $part);

        $brands = [];
        foreach (preg_split('/,|\s+và\s+/u', $part) as $raw) {
            $tokens = preg_split('/\s+/u', trim($raw)) ?: [];
            // Bỏ chữ thường ở đầu ("khách sạn Marriott") và cắt từ chữ thường đầu tiên ở sau ("Baemin giao đồ ăn").
            while ($tokens !== [] && ! self::startsUpper($tokens[0])) {
                array_shift($tokens);
            }
            $kept = [];
            foreach ($tokens as $t) {
                if (! self::startsUpper($t)) {
                    break;
                }
                $kept[] = $t;
            }
            $name = trim(implode(' ', $kept));
            if (mb_strlen($name) >= 2 && ! preg_match('/^MCC\b/u', $name)) {
                $brands[] = $name;
            }
        }

        return array_values(array_unique($brands));
    }

    /** @return list<string> */
    private static function clauses(string $answer): array
    {
        // Tách theo ". " (không cắt "Booking.com", "Co.opMart") và ";".
        $parts = preg_split('/(?<=[.;!])\s+(?=\p{Lu})|;\s*/u', $answer) ?: [];

        return array_values(array_filter(array_map(fn ($p) => trim($p, " \t\n\r\0\x0B;"), $parts), fn ($p) => $p !== ''));
    }

    /** @param  array<string, array{name: string, mcc: string, note: string}>  $result */
    private static function add(array &$result, string $brand, string $mcc, string $clause): void
    {
        // Gộp "Grab Food" / "GrabFood" thành một merchant (so khoá bỏ khoảng trắng).
        $k = str_replace(' ', '', self::key($brand)).'|'.$mcc;
        $result[$k] ??= ['name' => $brand, 'mcc' => $mcc, 'note' => ''];
        if (! str_contains($result[$k]['note'], $clause)) {
            $result[$k]['note'] = trim($result[$k]['note'].' '.$clause);
        }
    }

    /** @return list<string> */
    private static function codes(string $clause): array
    {
        // Bỏ mã bị phủ định: "không phải 5812", "khong phai MCC 5812".
        $clause = (string) preg_replace('/(không phải|khong phai)\s*(\(?\s*MCC\s*)?\d{4}/iu', ' ', $clause);
        // Số 4 chữ số đứng riêng (không thuộc "56.000"); bỏ số dạng năm 19xx/20xx.
        preg_match_all('/(?<![\d.,])(\d{4})(?![\d.,]\d)/', $clause, $m);

        return array_values(array_unique(array_filter($m[1], fn ($c) => (int) $c >= 742 && (int) $c <= 9999 && ! preg_match('/^(19|20)\d\d$/', $c))));
    }

    private static function startsUpper(string $token): bool
    {
        $first = mb_substr($token, 0, 1);

        return $first !== '' && (mb_strtoupper($first) === $first) && preg_match('/\p{L}|\d/u', $first) === 1;
    }

    public static function key(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($s))));
    }

    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}
