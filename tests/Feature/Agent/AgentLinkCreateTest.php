<?php

namespace Tests\Feature\Agent;

use App\Models\Agent\AgentClient;
use App\Models\Agent\UserChannelAccount;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\AffiliateCacheService;
use App\Services\ProductDataService;
use App\Services\UrlResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Tạo link qua Agent API: phải đi đúng luồng web (DashboardController::store) và đúng user đã liên kết. */
class AgentLinkCreateTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['agent.enabled' => true]);
        Cache::flush();
        RateLimiter::clear('agent_link_create:1');

        AgentClient::create([
            'name' => 'Zalo Bot', 'key_id' => 'agt_test', 'secret_hash' => hash('sha256', self::SECRET),
            'scopes' => ['link', 'links', 'cashback'],
        ]);

        $this->user = User::factory()->create(['username' => 'khach1', 'status' => 'active']);
        UserChannelAccount::create(['user_id' => $this->user->id, 'channel' => 'zalo', 'external_id' => 'z1', 'verified_at' => now()]);

        Setting::set('affiliate.dashboard.strategy', 'direct');
        Setting::set('affiliate.direct.shopee_affiliate_id', '12345');
        Setting::set('affiliate.direct.resolve_shortlink', 'false');

        $resolver = $this->createMock(UrlResolverService::class);
        $resolver->method('resolve')->willReturnArgument(0);
        $resolver->method('isShopeeLanding')->willReturn(true);
        $this->app->instance(UrlResolverService::class, $resolver);

        $cache = $this->createMock(AffiliateCacheService::class);
        $cache->method('extractItemId')->willReturn(null);
        $this->app->instance(AffiliateCacheService::class, $cache);

        $product = $this->createMock(ProductDataService::class);
        $product->method('getByUrl')->willReturn(['success' => false]);
        $this->app->instance(ProductDataService::class, $product);
    }

    private function signed(string $method, string $uri, array $data = [])
    {
        $ts = time();
        $nonce = bin2hex(random_bytes(8));
        $body = $method === 'GET' ? '' : json_encode($data);
        $sig = hash_hmac('sha256', $ts."\n".$nonce."\n".$method."\n".$uri."\n".$body, hash('sha256', self::SECRET));
        $server = [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_AGENT_KEY' => 'agt_test', 'HTTP_X_AGENT_TIMESTAMP' => (string) $ts,
            'HTTP_X_AGENT_NONCE' => $nonce, 'HTTP_X_AGENT_SIGNATURE' => $sig,
        ];

        return $this->call($method, $uri, [], [], [], $server, $method === 'GET' ? null : $body);
    }

    private function create(array $extra = [])
    {
        return $this->signed('POST', '/api/agent/v1/links', $extra + ['channel' => 'zalo', 'external_id' => 'z1', 'original_url' => 'https://shopee.vn/product/100/200']);
    }

    #[Test]
    public function creates_link_for_linked_user_through_the_web_flow(): void
    {
        $other = User::factory()->create(['username' => 'khach2']);

        $res = $this->create(['user_id' => $other->id])->assertOk();

        $link = LinkRequest::first();
        $this->assertSame($this->user->id, $link->user_id);
        $this->assertSame(1, LinkRequest::count());
        $this->assertStringContainsString('sub_id=khach1', $link->affiliate_url);
        $res->assertJsonPath('data.link_id', $link->id)->assertJsonPath('data.status', 'completed');
        $this->assertSame($link->affiliate_url, $res->json('data.affiliate_url'));
        $this->assertArrayNotHasKey('estimated_cashback_partner', $res->json('data'));
    }

    #[Test]
    public function unlinked_zalo_id_creates_nothing(): void
    {
        $this->signed('POST', '/api/agent/v1/links', ['channel' => 'zalo', 'external_id' => 'zNope', 'original_url' => 'https://shopee.vn/product/1/2'])
            ->assertNotFound()->assertJson(['code' => 'not_linked']);

        $this->assertSame(0, LinkRequest::count());
    }

    #[Test]
    public function invalid_url_is_rejected_without_creating_a_link(): void
    {
        $r = $this->create(['original_url' => 'khong-phai-url']); $r->assertStatus(422)->assertJson(['code' => 'invalid_url']);

        $this->assertSame(0, LinkRequest::count());
    }

    #[Test]
    public function same_idempotency_key_returns_same_link(): void
    {
        $a = $this->create(['idempotency_key' => 'zalo-msg-0001'])->assertOk();
        $b = $this->create(['idempotency_key' => 'zalo-msg-0001'])->assertOk();

        $this->assertSame(1, LinkRequest::count());
        $this->assertSame($a->json('data.link_id'), $b->json('data.link_id'));
    }

    #[Test]
    public function show_returns_only_own_links(): void
    {
        $mine = $this->create()->json('data.link_id');
        $other = User::factory()->create(['username' => 'khach2']);
        $theirs = LinkRequest::create(['user_id' => $other->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'Shopee', 'status' => 'completed']);

        $this->signed('GET', "/api/agent/v1/links/{$mine}?channel=zalo&external_id=z1")->assertOk()->assertJsonPath('data.link_id', $mine);
        $this->signed('GET', "/api/agent/v1/links/{$theirs->id}?channel=zalo&external_id=z1")->assertNotFound();
    }

    #[Test]
    public function stuck_processing_link_is_reported_as_timed_out(): void
    {
        $link = LinkRequest::create(['user_id' => $this->user->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'Shopee', 'status' => 'processing']);
        $link->forceFill(['created_at' => now()->subSeconds(200)])->saveQuietly();

        $this->signed('GET', "/api/agent/v1/links/{$link->id}?channel=zalo&external_id=z1")
            ->assertOk()->assertJsonPath('data.status', 'processing')->assertJsonPath('data.timed_out', true);
    }

    #[Test]
    public function create_is_rate_limited_per_user(): void
    {
        config(['agent.links.create_per_minute' => 2]);
        RateLimiter::clear("agent_link_create:{$this->user->id}");

        $this->create()->assertOk();
        $this->create()->assertOk();
        $this->create()->assertStatus(429)->assertJson(['code' => 'rate_limited']);

        $this->assertSame(2, LinkRequest::count());
    }
}
