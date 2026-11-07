<?php

namespace App\Services\Social;

use App\Models\SocialReel;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Gọi Meta Graph API chính thức cho Reels của CHÍNH Page Facebook / Instagram Professional
 * của HoanTien (cấu hình `services.meta`).
 *
 * - Token gửi qua header Authorization, không nằm trong URL; không ghi token/body vào log.
 * - Không bao giờ ném lỗi ra ngoài: mọi kết quả trả mảng ['ok' => bool, ..., 'error' => ?string].
 */
class MetaGraphClient
{
    /** Số trang media IG tối đa khi tìm Reels theo link (mỗi trang 100). */
    private const IG_MEDIA_MAX_PAGES = 5;

    /**
     * Các trang media IG đã tải trong request này (nhập nhiều Reels không phải tải lại).
     *
     * @var array<int, array<int, array<string, mixed>>>
     */
    private array $igPages = [];

    private ?string $igNext = null;

    public function __construct(private readonly MetaConfig $config) {}

    public function configured(string $platform): bool
    {
        return match ($platform) {
            SocialReel::FACEBOOK => $this->config->pageId() !== '' && $this->config->pageToken() !== '',
            SocialReel::INSTAGRAM => $this->config->igUserId() !== '' && $this->config->igToken() !== '',
            default => false,
        };
    }

    /**
     * Liệt kê Reels của chính Page / tài khoản IG đã kết nối (mới nhất trước, tối đa ~500).
     * Mọi Reels trả về đều thuộc tài khoản đã kết nối nên không cần xác minh thêm.
     *
     * @return array{ok: bool, items: list<array{media_id: string, permalink: string, title: ?string, created_at: ?string}>, error: ?string}
     */
    public function listReels(string $platform): array
    {
        if (! $this->configured($platform)) {
            return ['ok' => false, 'items' => [], 'error' => 'Chưa cấu hình Meta API cho '.(SocialReel::PLATFORMS[$platform] ?? $platform).'.'];
        }

        $facebook = $platform === SocialReel::FACEBOOK;
        $url = $this->url($facebook ? $this->config->pageId().'/video_reels' : $this->config->igUserId().'/media');
        $query = $facebook
            ? ['fields' => 'id,permalink_url,description,created_time', 'limit' => 100]
            : ['fields' => 'id,permalink,caption,timestamp,media_product_type', 'limit' => 100];
        $items = [];

        for ($page = 0; $page < self::IG_MEDIA_MAX_PAGES && $url !== null; $page++) {
            $response = $this->send(fn () => $this->http($platform)->get($url, $query));

            if ($response === null || ! $response->successful()) {
                return ['ok' => false, 'items' => $items, 'error' => $this->errorOf($response, 'list_reels')];
            }

            foreach ((array) $response->json('data', []) as $media) {
                if (! $facebook && ($media['media_product_type'] ?? null) !== 'REELS') {
                    continue;
                }

                $permalink = (string) ($media[$facebook ? 'permalink_url' : 'permalink'] ?? '');
                if ($facebook && str_starts_with($permalink, '/')) {
                    $permalink = 'https://www.facebook.com'.$permalink;
                }

                if (! isset($media['id']) || $permalink === '') {
                    continue;
                }

                $text = trim((string) ($media[$facebook ? 'description' : 'caption'] ?? ''));
                $items[] = [
                    'media_id' => (string) $media['id'],
                    'permalink' => $permalink,
                    'title' => $text !== '' ? mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 150) : null,
                    'created_at' => $media[$facebook ? 'created_time' : 'timestamp'] ?? null,
                ];
            }

            // Link trang sau Meta trả về đã chứa sẵn tham số.
            $url = $response->json('paging.next');
            $query = [];
        }

        return ['ok' => true, 'items' => $items, 'error' => null];
    }

    /**
     * Xác minh Reels thuộc tài khoản đã kết nối và trả về media ID.
     *
     * @return array{ok: bool, media_id: ?string, error: ?string}
     */
    public function verify(string $platform, string $permalink, ?string $mediaId = null): array
    {
        if (! $this->configured($platform)) {
            return $this->fail('Chưa cấu hình Meta API cho '.(SocialReel::PLATFORMS[$platform] ?? $platform).'.');
        }

        return $platform === SocialReel::FACEBOOK
            ? $this->verifyFacebook($permalink, $mediaId)
            : $this->verifyInstagram($permalink, $mediaId);
    }

    /**
     * @return array{ok: bool, comment_id: ?string, error: ?string}
     */
    public function postComment(string $platform, string $mediaId, string $message): array
    {
        if (! $this->configured($platform)) {
            return ['ok' => false, 'comment_id' => null, 'error' => 'Chưa cấu hình Meta API.'];
        }

        $response = $this->send(fn () => $this->http($platform)->asForm()->post($this->url($mediaId.'/comments'), [
            'message' => $message,
        ]));

        $id = $response?->json('id');

        if ($response === null || ! $response->successful() || ! is_string($id) || $id === '') {
            return ['ok' => false, 'comment_id' => null, 'error' => $this->errorOf($response, 'comment')];
        }

        return ['ok' => true, 'comment_id' => $id, 'error' => null];
    }

    public static function facebookIdFromUrl(string $url): ?string
    {
        foreach (['#/reels?/(\d+)#', '#/videos/(?:[^/?]+/)?(\d+)#', '#[?&]v=(\d+)#'] as $pattern) {
            if (preg_match($pattern, $url, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    public static function instagramShortcodeFromUrl(string $url): ?string
    {
        return preg_match('#instagram\.com/(?:[^/?]+/)?(?:reels?|p)/([A-Za-z0-9_-]+)#i', $url, $m) ? $m[1] : null;
    }

    /** @return array{ok: bool, media_id: ?string, error: ?string} */
    private function verifyFacebook(string $permalink, ?string $mediaId): array
    {
        $id = filled($mediaId) ? trim((string) $mediaId) : self::facebookIdFromUrl($permalink);

        if ($id === null || ! preg_match('/^\d+$/', $id)) {
            return $this->fail('Không đọc được ID Reels từ link. Hãy nhập Media ID (số trong link facebook.com/reel/…).');
        }

        $response = $this->send(fn () => $this->http(SocialReel::FACEBOOK)->get($this->url($id), ['fields' => 'id,from']));

        if ($response === null || ! $response->successful()) {
            return $this->fail($this->errorOf($response, 'verify_fb'));
        }

        if ((string) $response->json('from.id') !== $this->config->pageId()) {
            return $this->fail('Reels này không thuộc Page Facebook đã kết nối.');
        }

        return ['ok' => true, 'media_id' => (string) $response->json('id', $id), 'error' => null];
    }

    /**
     * Tìm trong danh sách media của chính tài khoản IG đã kết nối — tìm thấy nghĩa là Reels thuộc tài khoản đó.
     *
     * @return array{ok: bool, media_id: ?string, error: ?string}
     */
    private function verifyInstagram(string $permalink, ?string $mediaId): array
    {
        $mediaId = filled($mediaId) ? trim((string) $mediaId) : null;
        $shortcode = self::instagramShortcodeFromUrl($permalink);

        if ($mediaId === null && $shortcode === null) {
            return $this->fail('Không đọc được mã Reels từ link Instagram (dạng instagram.com/reel/…).');
        }

        for ($page = 0; $page < self::IG_MEDIA_MAX_PAGES; $page++) {
            if (! isset($this->igPages[$page])) {
                if ($page > 0 && $this->igNext === null) {
                    break;
                }

                // Trang đầu dùng tham số; link trang sau Meta trả về đã chứa sẵn tham số.
                $url = $page === 0 ? $this->url($this->config->igUserId().'/media') : $this->igNext;
                $query = $page === 0 ? ['fields' => 'id,permalink,shortcode', 'limit' => 100] : [];
                $response = $this->send(fn () => $this->http(SocialReel::INSTAGRAM)->get($url, $query));

                if ($response === null || ! $response->successful()) {
                    return $this->fail($this->errorOf($response, 'verify_ig'));
                }

                $this->igPages[$page] = (array) $response->json('data', []);
                $this->igNext = $response->json('paging.next');
            }

            foreach ($this->igPages[$page] as $media) {
                $code = $media['shortcode'] ?? self::instagramShortcodeFromUrl((string) ($media['permalink'] ?? ''));

                if (($mediaId !== null && ($media['id'] ?? null) === $mediaId) || ($shortcode !== null && $code === $shortcode)) {
                    return ['ok' => true, 'media_id' => (string) $media['id'], 'error' => null];
                }
            }
        }

        return $this->fail('Không tìm thấy Reels này trong tài khoản Instagram đã kết nối.');
    }

    private function http(string $platform): PendingRequest
    {
        $timeout = (int) config('services.meta.timeout', 10);

        $token = $platform === SocialReel::INSTAGRAM ? $this->config->igToken() : $this->config->pageToken();

        return Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(min(5, $timeout))
            ->timeout($timeout);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.meta.graph_url'), '/')
            .'/'.trim((string) config('services.meta.graph_version'), '/')
            .'/'.ltrim($path, '/');
    }

    private function send(callable $call): ?Response
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            // Chỉ ghi loại lỗi: thông điệp exception có thể chứa URL/header.
            Log::warning('[MetaGraph] Lỗi kết nối', ['exception' => $e::class]);

            return null;
        }
    }

    private function errorOf(?Response $response, string $action): string
    {
        if ($response === null) {
            return 'Không kết nối được Meta API.';
        }

        $message = (string) $response->json('error.message', 'HTTP '.$response->status());
        $code = $response->json('error.code');

        Log::warning('[MetaGraph] API trả lỗi', ['action' => $action, 'status' => $response->status(), 'code' => $code]);

        return mb_substr('Meta API: '.$message.($code !== null ? ' (code '.$code.')' : ''), 0, 500);
    }

    /** @return array{ok: false, media_id: null, error: string} */
    private function fail(string $error): array
    {
        return ['ok' => false, 'media_id' => null, 'error' => $error];
    }
}
