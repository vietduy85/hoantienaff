<?php

namespace App\Http\Middleware;

use App\Models\Agent\AgentClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Xác thực Agent cho /api/agent/v1/*. Dùng: `agent.auth:cashback`.
 *
 * Headers: X-Agent-Key (key_id), X-Agent-Timestamp (unix giây), X-Agent-Nonce (8-64 ký tự, mỗi request một giá trị),
 * X-Agent-Signature.
 * Signature = hex(HMAC-SHA256(key = sha256(secret), msg = "{ts}\n{nonce}\n{METHOD}\n{request_uri}\n{raw_body}")).
 * Server chỉ lưu sha256(secret). Mỗi nonce dùng một lần (chống replay) và chữ ký hết hạn theo `agent.signature_ttl`.
 * Không tin IP (trustProxies='*').
 */
class AuthenticateAgent
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! config('agent.enabled') || ! config("agent.features.{$feature}", false)) {
            abort(404);
        }

        $keyId = (string) $request->header('X-Agent-Key', '');
        $timestamp = (string) $request->header('X-Agent-Timestamp', '');
        $nonce = (string) $request->header('X-Agent-Nonce', '');
        $signature = strtolower((string) $request->header('X-Agent-Signature', ''));

        if ($keyId === '' || strlen($nonce) < 8 || strlen($nonce) > 64 || $signature === '' || ! ctype_digit($timestamp)) {
            return $this->deny();
        }

        if (abs(time() - (int) $timestamp) > (int) config('agent.signature_ttl')) {
            return $this->deny();
        }

        $client = AgentClient::where('key_id', $keyId)->first();

        if (! $client || ! $client->isActive() || ! $client->hasScope($feature)) {
            return $this->deny();
        }

        $message = $timestamp."\n".$nonce."\n".$request->method()."\n".$request->getRequestUri()."\n".$request->getContent();
        $expected = hash_hmac('sha256', $message, $client->secret_hash);

        if (! hash_equals($expected, $signature)) {
            return $this->deny();
        }

        // Mỗi nonce chỉ dùng được một lần trong cửa sổ hiệu lực.
        $ttl = (int) config('agent.signature_ttl') * 2;
        if (! Cache::add("agent_nonce:{$client->id}:{$nonce}", 1, $ttl)) {
            return $this->deny();
        }

        $client->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('agent_client', $client);

        return $next($request);
    }

    private function deny(): Response
    {
        return response()->json(['ok' => false, 'code' => 'unauthorized'], 401);
    }
}
