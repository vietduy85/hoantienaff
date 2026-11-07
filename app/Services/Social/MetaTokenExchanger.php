<?php

namespace App\Services\Social;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * "Kết nối nhanh": đổi token NGƯỜI DÙNG ngắn hạn thành dài hạn (~60 ngày), rồi lấy token PAGE
 * từ token dài hạn đó (token Page này không hết hạn) và lưu vào cấu hình Kho Reels.
 *
 * Cần App ID + App Secret của Meta App. Token / secret gửi bằng POST body hoặc header
 * Authorization, không nằm trong URL, không ghi log; mọi lỗi trả về dạng thông điệp an toàn.
 */
class MetaTokenExchanger
{
    public function __construct(private readonly MetaConfig $config) {}

    /**
     * @return array{ok: bool, message: string}
     */
    public function connect(string $shortToken, ?string $pageId = null): array
    {
        $appId = $this->config->appId();
        $secret = $this->config->appSecret();
        $shortToken = trim($shortToken);

        if ($appId === '' || $secret === '') {
            return $this->fail('Chưa có App ID / App Secret của Meta App.');
        }

        if ($shortToken === '') {
            return $this->fail('Chưa nhập token ngắn hạn.');
        }

        // 1) Token người dùng ngắn hạn -> dài hạn.
        $exchange = $this->send(fn () => $this->http()->asForm()->post($this->url('oauth/access_token'), [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $appId,
            'client_secret' => $secret,
            'fb_exchange_token' => $shortToken,
        ]));

        $longToken = (string) $exchange?->json('access_token');
        if ($exchange === null || ! $exchange->successful() || $longToken === '') {
            return $this->fail($this->errorOf($exchange, 'exchange', 'Không đổi được token dài hạn'));
        }

        // 2) Danh sách Page người dùng quản lý (kèm token Page + Instagram liên kết).
        $accounts = $this->send(fn () => $this->http($longToken)->get($this->url('me/accounts'), [
            'fields' => 'id,name,access_token,instagram_business_account{id,username}',
            'limit' => 100,
        ]));

        if ($accounts === null || ! $accounts->successful()) {
            return $this->fail($this->errorOf($accounts, 'accounts', 'Không lấy được danh sách Page'));
        }

        $pages = collect((array) $accounts->json('data', []))->filter(fn ($p) => isset($p['id'], $p['access_token']))->values();
        $wanted = trim((string) ($pageId ?: $this->config->pageId()));

        $page = $wanted !== ''
            ? $pages->firstWhere('id', $wanted)
            : ($pages->count() === 1 ? $pages->first() : null);

        if ($page === null) {
            if ($pages->isEmpty()) {
                return $this->fail('Token này không quản lý Page nào (cần quyền pages_show_list và là Admin của Page).');
            }

            $list = $pages->map(fn ($p) => ($p['name'] ?? '?').' ('.$p['id'].')')->implode(', ');

            return $this->fail($wanted !== ''
                ? "Token không quản lý Page ID $wanted. Các Page có: $list."
                : "Token quản lý nhiều Page, hãy nhập Page ID cần dùng. Các Page có: $list.");
        }

        // 3) Hạn dùng của token Page (0 = không hết hạn).
        $debug = $this->send(fn () => $this->http($appId.'|'.$secret)->get($this->url('debug_token'), ['input_token' => $page['access_token']]));
        $expires = $debug?->successful() ? (int) $debug->json('data.expires_at', 0) : 0;

        $save = [
            'page_id' => (string) $page['id'],
            'page_token' => (string) $page['access_token'],
            'clear_page_token' => false,
        ];

        $ig = $page['instagram_business_account']['id'] ?? null;
        if ($ig !== null) {
            $save['ig_user_id'] = (string) $ig;
        }

        $this->config->save($save);
        $this->config->recordTokenInfo([
            'page_name' => (string) ($page['name'] ?? $page['id']),
            'connected_at' => now()->format('d/m/Y H:i'),
            'expires_at' => $expires,
        ]);

        $name = $page['name'] ?? $page['id'];

        return [
            'ok' => true,
            'message' => "Đã kết nối Page $name. "
                .($expires === 0 ? 'Token Page không hết hạn. ' : 'Token hết hạn lúc '.date('d/m/Y H:i', $expires).'. ')
                .($ig !== null
                    ? 'Đã tự điền Instagram User ID.'
                    : 'Page này chưa liên kết Instagram Professional.'),
        ];
    }

    private function http(?string $bearer = null): PendingRequest
    {
        $timeout = (int) config('services.meta.timeout', 10);
        $request = Http::acceptJson()->connectTimeout(min(5, $timeout))->timeout($timeout);

        return $bearer !== null ? $request->withToken($bearer) : $request;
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
            // Chỉ ghi loại lỗi: thông điệp exception có thể chứa URL/tham số.
            Log::warning('[MetaToken] Lỗi kết nối', ['exception' => $e::class]);

            return null;
        }
    }

    private function errorOf(?Response $response, string $action, string $prefix): string
    {
        if ($response === null) {
            return 'Không kết nối được Meta API.';
        }

        $code = $response->json('error.code');
        Log::warning('[MetaToken] API trả lỗi', ['action' => $action, 'status' => $response->status(), 'code' => $code]);

        return mb_substr($prefix.': '.$response->json('error.message', 'HTTP '.$response->status()).($code !== null ? " (code $code)" : ''), 0, 500);
    }

    /** @return array{ok: false, message: string} */
    private function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
