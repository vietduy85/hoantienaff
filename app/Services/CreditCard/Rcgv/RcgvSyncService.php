<?php

namespace App\Services\CreditCard\Rcgv;

use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\RcgvPage;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Đồng bộ dữ liệu tham khảo từ rcgv.vn (được admin RCGV đồng ý quét thủ công, vài lần).
 *
 * Nguyên tắc:
 *  - Chỉ ghi vào bảng staging `credit_card_rcgv_pages`; việc áp vào dữ liệu thật là
 *    thao tác riêng của admin và CHỈ ở phạm vi MCC (thêm mã mới / điền ô trống /
 *    bổ sung merchant). Dữ liệu thẻ (phí, tỷ lệ hoàn, trần) KHÔNG tự áp vào chính sách.
 *  - Chỉ gọi host rcgv.vn qua HTTPS, khai báo User-Agent, giãn cách giữa các request,
 *    quét theo lô nhỏ (không chạy nền) và không đụng tới /wp-json/.
 */
class RcgvSyncService
{
    public const HOST = 'rcgv.vn';

    public const SITEMAPS = ['post-sitemap.xml', 'page-sitemap.xml'];

    private const USER_AGENT = 'HoanTienXYZ-DataSync/1.0 (quet thu cong, da duoc admin RCGV dong y)';

    private const MAX_BYTES = 3_000_000;

    /** Ghi chú của trang bị bộ bóc tách tự bỏ qua (phân biệt với admin bấm "Bỏ qua"). */
    public const AUTO_IGNORED = 'Không phải trang dữ liệu thẻ/MCC';

    /** Giây nghỉ giữa 2 request liên tiếp (tránh dồn tải lên trang nguồn). */
    private int $delayMicroseconds = 1_000_000;

    public function withoutDelay(): static
    {
        $this->delayMicroseconds = 0;

        return $this;
    }

    /**
     * Đọc sitemap, thêm URL mới ở trạng thái pending. Trả về số URL mới theo loại.
     *
     * @return array{card: int, mcc: int, total_seen: int}
     */
    public function discover(): array
    {
        $added = ['card' => 0, 'mcc' => 0, 'total_seen' => 0];

        foreach (self::SITEMAPS as $i => $sitemap) {
            if ($i > 0) {
                $this->pause();
            }

            foreach ($this->sitemapUrls('https://'.self::HOST.'/'.$sitemap) as $url) {
                $kind = $this->classifyUrl($url, $sitemap === 'post-sitemap.xml');
                if ($kind === null) {
                    continue;
                }
                $added['total_seen']++;

                $page = RcgvPage::query()->firstOrCreate(
                    ['url_hash' => hash('sha256', $url)],
                    [
                        'kind' => $kind,
                        'url' => $url,
                        'slug' => trim((string) parse_url($url, PHP_URL_PATH), '/'),
                        'mcc' => $kind === RcgvPage::KIND_MCC ? $this->mccFromUrl($url) : null,
                        'status' => RcgvPage::STATUS_PENDING,
                    ]
                );

                if ($page->wasRecentlyCreated) {
                    $added[$kind]++;
                }
            }
        }

        return $added;
    }

    /**
     * Đọc mục hỏi đáp "thương hiệu thuộc MCC nào" trên trang Check MCC (1 request) và lưu
     * vào staging (kind = mcc_faq). Trả về số câu hỏi đọc được.
     */
    public function fetchMerchantFaq(): int
    {
        $url = 'https://'.self::HOST.'/check-mcc/';
        $entries = RcgvMerchantFaqParser::entries($this->fetch($url));

        $page = RcgvPage::query()->firstOrNew(['url_hash' => hash('sha256', $url)]);
        $hash = hash('sha256', json_encode($entries, JSON_UNESCAPED_UNICODE));
        $page->fill([
            'kind' => RcgvPage::KIND_MCC_FAQ,
            'url' => $url,
            'slug' => 'check-mcc',
            'title' => 'Check MCC — hỏi đáp thương hiệu',
            'parsed' => ['entries' => $entries],
            'status' => $page->content_hash === null ? RcgvPage::STATUS_NEW
                : ($page->content_hash === $hash ? RcgvPage::STATUS_UNCHANGED : RcgvPage::STATUS_CHANGED),
            'content_hash' => $hash,
            'error' => null,
            'fetched_at' => now(),
        ])->save();

        return count($entries);
    }

    /**
     * Quét tối đa $limit trang đang pending. Trả về số trang đã xử lý và số còn lại.
     *
     * @return array{processed: int, remaining: int, errors: int}
     */
    public function scanBatch(int $limit = 8, ?string $kind = null): array
    {
        $pages = RcgvPage::query()
            ->where('status', RcgvPage::STATUS_PENDING)
            ->when($kind !== null, fn ($q) => $q->where('kind', $kind))
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $errors = 0;
        foreach ($pages as $i => $page) {
            if ($i > 0) {
                $this->pause();
            }
            $errors += $this->scanPage($page) ? 0 : 1;
        }

        return [
            'processed' => $pages->count(),
            'remaining' => RcgvPage::query()->where('status', RcgvPage::STATUS_PENDING)
                ->when($kind !== null, fn ($q) => $q->where('kind', $kind))->count(),
            'errors' => $errors,
        ];
    }

    /**
     * Đặt lại các trang đã quét về pending để quét lại. Không đụng trang đã áp, và
     * không đụng trang admin bấm "Bỏ qua" (chỉ quét lại trang bị bộ bóc tách tự bỏ qua).
     */
    public function queueRescan(): int
    {
        return RcgvPage::query()
            ->where(fn ($q) => $q
                ->whereIn('status', [
                    RcgvPage::STATUS_NEW, RcgvPage::STATUS_CHANGED,
                    RcgvPage::STATUS_UNCHANGED, RcgvPage::STATUS_ERROR,
                ])
                ->orWhere(fn ($w) => $w->where('status', RcgvPage::STATUS_IGNORED)->where('error', self::AUTO_IGNORED)))
            ->update(['status' => RcgvPage::STATUS_PENDING]);
    }

    private function scanPage(RcgvPage $page): bool
    {
        try {
            $html = $this->fetch($page->url);
            $parsed = $page->kind === RcgvPage::KIND_MCC
                ? self::parseMcc($html, $page->url)
                : self::parseCard($html);
        } catch (Throwable $e) {
            $page->update([
                'status' => RcgvPage::STATUS_ERROR,
                'error' => mb_substr($e->getMessage(), 0, 250),
                'fetched_at' => now(),
            ]);

            return false;
        }

        if ($parsed === null) {
            $page->update([
                'status' => RcgvPage::STATUS_IGNORED,
                'error' => self::AUTO_IGNORED,
                'fetched_at' => now(),
            ]);

            return true;
        }

        $hash = hash('sha256', json_encode($parsed['data'], JSON_UNESCAPED_UNICODE));
        $status = match (true) {
            $page->content_hash === null => RcgvPage::STATUS_NEW,
            $page->content_hash !== $hash => RcgvPage::STATUS_CHANGED,
            default => RcgvPage::STATUS_UNCHANGED,
        };

        $page->update([
            'title' => mb_substr((string) $parsed['title'], 0, 250),
            'parsed' => $parsed['data'],
            'content_hash' => $hash,
            'status' => $status,
            'error' => null,
            'source_modified_at' => $parsed['modified'],
            'fetched_at' => now(),
        ]);

        return true;
    }

    /**
     * Áp một trang MCC đã quét vào `credit_card_mcc_codes` — chỉ THÊM/BỔ SUNG:
     * mã mới ⇒ tạo (unverified); mã đã có ⇒ chỉ điền ô trống và thêm merchant chưa có.
     * Không bao giờ ghi đè nội dung admin đã nhập.
     *
     * @return 'created'|'updated'|'unchanged'
     */
    public function applyMcc(RcgvPage $page): string
    {
        if ($page->kind !== RcgvPage::KIND_MCC || ! preg_match('/^\d{4}$/', (string) $page->mcc)) {
            throw new \InvalidArgumentException('Chỉ áp được trang MCC hợp lệ.');
        }

        $name = trim((string) ($page->parsed['name'] ?? ''));
        $merchants = array_values(array_filter((array) ($page->parsed['merchants'] ?? [])));

        return DB::connection('creditcard')->transaction(function () use ($page, $name, $merchants) {
            $code = MccCode::query()->where('mcc', $page->mcc)->lockForUpdate()->first();

            if ($code === null) {
                MccCode::create([
                    'mcc' => $page->mcc,
                    'description_vi' => $name !== '' ? $name : null,
                    'keywords' => $merchants !== [] ? implode(', ', $merchants) : null,
                    'source' => 'rcgv.vn',
                    'verification_status' => MccCode::STATUS_UNVERIFIED,
                ]);
                $result = 'created';
            } else {
                $changes = [];
                if ($name !== '' && trim((string) $code->description_vi) === '') {
                    $changes['description_vi'] = $name;
                }
                $merged = $this->mergeKeywords((string) $code->keywords, $merchants);
                if ($merged !== trim((string) $code->keywords)) {
                    $changes['keywords'] = $merged;
                }
                if ($changes !== []) {
                    $code->update($changes);
                }
                $result = $changes === [] ? 'unchanged' : 'updated';
            }

            $page->update(['status' => RcgvPage::STATUS_APPLIED, 'applied_at' => now()]);

            return $result;
        });
    }

    /** @param  list<string>  $new */
    private function mergeKeywords(string $existing, array $new): string
    {
        $items = array_values(array_filter(array_map('trim', explode(',', $existing)), fn ($v) => $v !== ''));
        $seen = array_map(fn ($v) => mb_strtolower($v), $items);

        foreach ($new as $word) {
            $word = trim($word);
            if ($word !== '' && ! in_array(mb_strtolower($word), $seen, true)) {
                $items[] = $word;
                $seen[] = mb_strtolower($word);
            }
        }

        return implode(', ', $items);
    }

    // ---------------------------------------------------------------- HTTP

    private function fetch(string $url, int $redirectsLeft = 2): string
    {
        $this->assertAllowed($url);

        $response = Http::withUserAgent(self::USER_AGENT)
            ->timeout(20)
            ->withOptions(['allow_redirects' => false])
            ->get($url);

        // Bài đổi slug ⇒ 301. Chỉ đi theo khi đích vẫn là rcgv.vn (assertAllowed kiểm tra lại).
        if ($response->redirect() && $redirectsLeft > 0 && ($location = $response->header('Location')) !== '') {
            $target = str_starts_with($location, '/') ? 'https://'.self::HOST.$location : $location;

            return $this->fetch($target, $redirectsLeft - 1);
        }

        if (! $response->successful()) {
            throw new \RuntimeException('HTTP '.$response->status());
        }

        $body = $response->body();
        if (strlen($body) > self::MAX_BYTES) {
            throw new \RuntimeException('Trang quá lớn');
        }

        return $body;
    }

    /** @return list<string> */
    private function sitemapUrls(string $sitemapUrl): array
    {
        $xml = @simplexml_load_string($this->fetch($sitemapUrl));
        if ($xml === false) {
            throw new \RuntimeException('Sitemap không đọc được: '.$sitemapUrl);
        }

        $urls = [];
        foreach ($xml->url ?? [] as $node) {
            $urls[] = trim((string) $node->loc);
        }

        return $urls;
    }

    private function assertAllowed(string $url): void
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== self::HOST) {
            throw new \InvalidArgumentException('Chỉ được truy cập https://'.self::HOST);
        }
        if (str_starts_with((string) ($parts['path'] ?? ''), '/wp-json')) {
            throw new \InvalidArgumentException('Không truy cập /wp-json/.');
        }
    }

    private function pause(): void
    {
        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }
    }

    // ------------------------------------------------------------- Phân loại

    /** @return 'card'|'mcc'|null */
    public function classifyUrl(string $url, bool $fromPostSitemap = false): ?string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        if (preg_match('#^check-mcc/mcc-\d{4}-[a-z0-9-]+$#', $path)) {
            return RcgvPage::KIND_MCC;
        }

        // Bài thẻ nằm ở gốc (`/ten-the/`), không có thư mục con; các trang tĩnh sẽ bị
        // loại ở bước bóc tách (không có bảng "Tiêu chí / Đánh giá").
        if ($path !== '' && ! str_contains($path, '/') && $fromPostSitemap) {
            return RcgvPage::KIND_CARD;
        }

        return null;
    }

    private function mccFromUrl(string $url): ?string
    {
        return preg_match('#/mcc-(\d{4})-#', $url, $m) ? $m[1] : null;
    }

    // ------------------------------------------------------------ Bóc tách

    /**
     * @return array{title: string, data: array<string, mixed>, modified: CarbonImmutable|null}|null
     */
    public static function parseCard(string $html): ?array
    {
        $xp = self::xpath($html);

        $facts = [];
        foreach ($xp->query('//table') as $table) {
            $headers = [];
            foreach ($xp->query('.//th', $table) as $th) {
                $headers[] = self::clean($th->textContent);
            }
            if (($headers[0] ?? '') !== 'Tiêu chí') {
                continue;
            }
            foreach ($xp->query('.//tr', $table) as $tr) {
                $cells = $xp->query('./td', $tr);
                if ($cells->length >= 2) {
                    $key = self::clean($cells->item(0)->textContent);
                    if ($key !== '') {
                        $facts[$key] = self::clean($cells->item(1)->textContent);
                    }
                }
            }
            break;
        }

        // Khối "Thông số quan trọng" (mọi bài thẻ đều có, sinh từ dữ liệu có cấu trúc của RCGV).
        $specs = [];
        foreach ($xp->query('//section[contains(@class,"ncs-premium-specs")]//div[contains(@class,"ncs-spec-row")]') as $row) {
            $label = self::clean((string) $xp->query('.//span', $row)->item(0)?->textContent);
            $value = self::clean((string) $xp->query('.//strong', $row)->item(0)?->textContent);
            if ($label !== '' && $value !== '') {
                $specs[$label] = $value;
            }
        }

        if ($facts === [] && $specs === []) {
            return null;
        }

        // Câu "Phí thường niên của thẻ X là …" ở phần FAQ — dùng để phát hiện mâu thuẫn trong bài.
        $text = self::clean((string) $xp->query('//body')->item(0)?->textContent);
        $feeSentence = preg_match('/Phí thường niên của thẻ .{2,120}? là ([^.]{1,80}(?:\.\d{3})*[^.]{0,40})\./u', $text, $fm)
            ? self::clean($fm[1]) : null;

        $title = self::clean((string) $xp->query('//h1')->item(0)?->textContent);

        // Mã MCC được nêu trong mục "Khi nào nên dùng ...?" (chỉ câu có chữ MCC).
        $mccCodes = [];
        foreach ($xp->query('//h2[contains(., "Khi nào nên dùng")]') as $h2) {
            for ($n = $h2->nextSibling; $n !== null; $n = $n->nextSibling) {
                if ($n instanceof DOMElement && strtolower($n->tagName) === 'h2') {
                    break;
                }
                foreach (preg_split('/\R/u', (string) $n->textContent) as $line) {
                    if (stripos($line, 'MCC') !== false && preg_match_all('/\b(\d{4})\b/', $line, $m)) {
                        $mccCodes = array_merge($mccCodes, $m[1]);
                    }
                }
            }
        }

        return [
            'title' => $title,
            'data' => [
                'facts' => $facts,
                'specs' => $specs,
                'fee_sentence' => $feeSentence,
                'mcc_codes' => array_values(array_unique($mccCodes)),
            ],
            'modified' => self::modifiedAt($html),
        ];
    }

    /**
     * @return array{title: string, data: array<string, mixed>, modified: CarbonImmutable|null}|null
     */
    public static function parseMcc(string $html, string $url): ?array
    {
        if (! preg_match('#/mcc-(\d{4})-#', $url, $m)) {
            return null;
        }
        $mcc = $m[1];

        $xp = self::xpath($html);
        $title = self::clean((string) $xp->query('//title')->item(0)?->textContent);

        $name = preg_match('/Mã MCC\s+(.+?)\s*\|/u', $title, $t) ? self::clean($t[1]) : '';
        if ($name === '') {
            return null;
        }

        $text = self::clean((string) $xp->query('//body')->item(0)?->textContent);
        $merchants = [];
        if (preg_match('/các merchant có thể liên quan đến MCC '.$mcc.' gồm:\s*(.+?)\.\s*Danh sách này/u', $text, $mm)) {
            $merchants = array_values(array_filter(array_map('trim', explode(',', $mm[1]))));
        }

        return [
            'title' => 'MCC '.$mcc.' — '.$name,
            'data' => ['mcc' => $mcc, 'name' => $name, 'merchants' => $merchants],
            'modified' => self::modifiedAt($html),
        ];
    }

    private static function xpath(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($dom);
    }

    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private static function modifiedAt(string $html): ?CarbonImmutable
    {
        if (preg_match('/"dateModified":"([^"]+)"/', $html, $m)) {
            try {
                return CarbonImmutable::parse($m[1]);
            } catch (Throwable) {
            }
        }

        return null;
    }
}
