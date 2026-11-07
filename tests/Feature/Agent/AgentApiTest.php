<?php

namespace Tests\Feature\Agent;

use App\Models\Agent\AgentAuditLog;
use App\Models\Agent\AgentClient;
use App\Models\Agent\AgentLinkCode;
use App\Models\Agent\UserChannelAccount;
use App\Models\AffiliateOrderItem;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

class AgentApiTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const SECRET = 'test-secret';

    private AgentClient $client;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        config(['agent.enabled' => true, 'agent.web_button_users' => ['*']]);
        Cache::flush();

        $this->client = AgentClient::create([
            'name' => 'Zalo Bot',
            'key_id' => 'agt_test',
            'secret_hash' => hash('sha256', self::SECRET),
            'scopes' => ['link', 'cashback', 'credit_card'],
        ]);
    }

    private function signed(string $method, string $uri, array $data = [], ?int $ts = null, ?string $keyId = null)
    {
        $ts ??= time();
        $body = $method === 'GET' ? '' : json_encode($data);
        $nonce = bin2hex(random_bytes(8));
        $sig = hash_hmac('sha256', $ts."\n".$nonce."\n".$method."\n".$uri."\n".$body, hash('sha256', self::SECRET));
        $headers = ['X-Agent-Key' => $keyId ?? 'agt_test', 'X-Agent-Timestamp' => (string) $ts, 'X-Agent-Nonce' => $nonce, 'X-Agent-Signature' => $sig];

        return $method === 'GET' ? $this->getEmptyBody($uri, $headers) : $this->postJson($uri, $data, $headers);
    }

    /** GET thật sự không có body (getJson của Laravel gửi "[]"). */
    private function getEmptyBody(string $uri, array $headers)
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('GET', $uri, [], [], [], $server);
    }

    private function link(User $user, string $zaloId = 'z1'): void
    {
        UserChannelAccount::create(['user_id' => $user->id, 'channel' => 'zalo', 'external_id' => $zaloId, 'verified_at' => now()]);
    }

    private function makeUser(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['username' => 'khach1', 'status' => 'active']);
    }

    #[Test]
    public function disabled_flag_returns_404_and_does_not_touch_data(): void
    {
        config(['agent.enabled' => false]);

        $this->signed('GET', '/api/agent/v1/link/status?channel=zalo&external_id=z1')->assertNotFound();
    }

    #[Test]
    public function rejects_bad_signature_old_timestamp_unknown_key_and_replay(): void
    {
        $uri = '/api/agent/v1/link/status?channel=zalo&external_id=z1';

        $this->getEmptyBody($uri, ['X-Agent-Key' => 'agt_test', 'X-Agent-Timestamp' => (string) time(), 'X-Agent-Nonce' => 'abcdefgh12', 'X-Agent-Signature' => 'bad'])->assertUnauthorized();
        $this->signed('GET', $uri, [], time() - 4000)->assertUnauthorized();
        $this->signed('GET', $uri, [], null, 'agt_nope')->assertUnauthorized();

        // hai request giống hệt trong cùng một giây (nonce khác nhau) đều hợp lệ
        $this->signed('GET', $uri)->assertOk();
        $this->signed('GET', $uri)->assertOk();
        // cùng nonce gửi lại => bị chặn
        $ts = time();
        $sig = hash_hmac('sha256', $ts."\nnonce-12345\nGET\n".$uri."\n", hash('sha256', self::SECRET));
        $h = ['X-Agent-Key' => 'agt_test', 'X-Agent-Timestamp' => (string) $ts, 'X-Agent-Nonce' => 'nonce-12345', 'X-Agent-Signature' => $sig];
        $this->getEmptyBody($uri, $h)->assertOk();
        $this->getEmptyBody($uri, $h)->assertUnauthorized();
    }

    #[Test]
    public function revoked_or_wrong_scope_client_is_denied(): void
    {
        $this->client->update(['scopes' => ['link']]);
        $this->signed('GET', '/api/agent/v1/cashback/wallet?channel=zalo&external_id=z1')->assertUnauthorized();

        $this->client->update(['scopes' => ['link', 'cashback'], 'revoked_at' => now()]);
        $this->signed('GET', '/api/agent/v1/link/status?channel=zalo&external_id=z1')->assertUnauthorized();
    }

    private function claim(string $code, string $zaloId = 'z1')
    {
        return $this->signed('POST', '/api/agent/v1/link/claim', ['channel' => 'zalo', 'external_id' => $zaloId, 'code' => $code]);
    }

    #[Test]
    public function web_issues_code_and_bot_claim_links_account_once(): void
    {
        $user = $this->makeUser(['email' => 'khach1@example.com']);

        $issued = $this->actingAs($user)->postJson('/zalo-link-code')->assertOk()->json();
        $this->assertSame(8, strlen($issued['code']));
        $this->assertStringNotContainsString($issued['code'], (string) AgentLinkCode::value('code_hash'));

        // gõ thường, có khoảng trắng/gạch vẫn nhận
        $this->claim(' '.strtolower($issued['code']).' ')->assertOk();
        $this->assertSame($user->id, UserChannelAccount::where('external_id', 'z1')->value('user_id'));

        // dùng lại mã => không được, và không tạo thêm liên kết
        $this->claim($issued['code'], 'z2')->assertStatus(422)->assertJson(['code' => 'invalid_or_expired']);
        $this->assertSame(1, UserChannelAccount::count());
    }

    #[Test]
    public function wrong_expired_and_replaced_codes_are_rejected(): void
    {
        $user = $this->makeUser(['email' => 'khach1@example.com']);

        $this->claim('ABCDEFGH')->assertStatus(422);

        $old = $this->actingAs($user)->postJson('/zalo-link-code')->json('code');
        $new = $this->actingAs($user)->postJson('/zalo-link-code')->json('code');
        $this->claim($old)->assertStatus(422); // mã cũ bị vô hiệu khi tạo mã mới

        AgentLinkCode::query()->update(['expires_at' => now()->subMinute()]);
        $this->claim($new)->assertStatus(422); // hết hạn

        $this->assertSame(0, UserChannelAccount::count());
    }

    #[Test]
    public function claim_attempts_are_rate_limited_per_zalo_id(): void
    {
        $user = $this->makeUser(['email' => 'khach1@example.com']);
        $code = $this->actingAs($user)->postJson('/zalo-link-code')->json('code');

        for ($i = 0; $i < 10; $i++) {
            $this->claim('ZZZZZZZZ')->assertStatus(422);
        }
        // hết lượt thử: mã đúng cũng bị từ chối
        $this->claim($code)->assertStatus(422);
        $this->assertSame(0, UserChannelAccount::count());
    }

    #[Test]
    public function already_linked_zalo_id_cannot_be_taken_over_by_another_user(): void
    {
        $owner = $this->makeUser(['email' => 'a@example.com']);
        $other = $this->makeUser(['username' => 'khach2', 'email' => 'b@example.com']);
        $this->link($owner, 'z1');

        $code = $this->actingAs($other)->postJson('/zalo-link-code')->json('code');
        $this->claim($code, 'z1')->assertStatus(422);

        $this->assertSame($owner->id, UserChannelAccount::where('external_id', 'z1')->value('user_id'));
    }

    #[Test]
    public function linked_user_cannot_issue_code_and_suspended_user_cannot_claim(): void
    {
        $user = $this->makeUser(['email' => 'a@example.com']);
        $code = $this->actingAs($user)->postJson('/zalo-link-code')->json('code');
        $user->update(['status' => 'suspended']);
        $this->claim($code)->assertStatus(422);

        $user->update(['status' => 'active']);
        $this->link($user, 'z9');
        $this->actingAs($user)->postJson('/zalo-link-code')->assertStatus(409);
    }

    #[Test]
    public function web_code_route_requires_login_and_allowlist_not_api_flag(): void
    {
        $this->postJson('/zalo-link-code')->assertUnauthorized();

        $user = $this->makeUser(['email' => 'a@example.com']);

        // User ngoài danh sách thử nghiệm: 404
        config(['agent.web_button_users' => ['nguoikhac']]);
        $this->actingAs($user)->postJson('/zalo-link-code')->assertNotFound();

        // Trong danh sách (không phân biệt hoa thường): được, kể cả khi API gateway tắt
        config(['agent.web_button_users' => ['khach1'], 'agent.enabled' => false]);
        $this->actingAs($user)->postJson('/zalo-link-code')->assertOk();
    }

    #[Test]
    public function dashboard_shows_zalo_button_only_for_allowlisted_unlinked_users(): void
    {
        $user = $this->makeUser(['email' => 'a@example.com']);

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertSee('Liên kết Zalo (để sử dụng ZaloBot)', false)
            ->assertSee('Sao chép nội dung', false);

        config(['agent.web_button_users' => ['nguoikhac']]);
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertDontSee('Liên kết Zalo');

        config(['agent.web_button_users' => ['khach1']]);
        $this->link($user);
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertDontSee('Liên kết Zalo');
    }

    #[Test]
    public function default_allowlist_contains_only_the_two_pilot_users(): void
    {
        $this->assertSame(['tintuctonghop103', 'vietduy85'], (require config_path('agent.php'))['web_button_users']);
    }

    #[Test]
    public function cashback_endpoints_require_link_and_never_trust_user_id(): void
    {
        $this->signed('GET', '/api/agent/v1/cashback/wallet?channel=zalo&external_id=zX')->assertNotFound()->assertJson(['code' => 'not_linked']);

        $me = $this->makeUser(['email' => 'a@example.com', 'wallet_balance' => 100000, 'bank_name' => 'VCB', 'bank_account_name' => 'Nguyen Van An', 'bank_account_number' => '0123456789']);
        $other = $this->makeUser(['username' => 'khach2', 'email' => 'b@example.com']);
        $this->link($me);

        foreach ([[$me, 'M1'], [$other, 'O1']] as [$u, $oid]) {
            AffiliateOrderItem::unguarded(fn () => AffiliateOrderItem::create([
                'user_id' => $u->id, 'order_id' => $oid, 'platform' => 'Shopee', 'item_id' => '1', 'item_name' => 'Ao',
                'username' => 'x', 'checkout_id' => 'CHK', 'shop_id' => 1, 'model_id' => 0, 'item_price' => 100000, 'commission_type' => 'Shopee Comm', 'shopee_commission_rate' => 10, 'shopee_commission' => 0, 'seller_commission_rate' => 0, 'total_product_commission' => 0, 'order_commission_shopee' => 0, 'order_commission_seller' => 0, 'total_order_commission' => 0, 'agreed_commission_rate' => 10, 'net_commission' => 0, 'cashback_rate' => 50, 'import_batch' => 'test', 'shop_name' => 'S', 'order_status' => 'UNPAID', 'ordered_at' => now(), 'affiliate_status' => 'Đang chờ xử lý', 'order_amount' => 200000, 'cashback_amount' => 5000, 'quantity' => 1,
            ]));
        }

        $w = $this->signed('GET', '/api/agent/v1/cashback/wallet?channel=zalo&external_id=z1&user_id='.$other->id);
        $w->assertOk()->assertJsonPath('data.balance', '100000.00')->assertJsonPath('data.pending_cashback', '5000.00');

        $orders = $this->signed('GET', '/api/agent/v1/cashback/orders?channel=zalo&external_id=z1')->assertOk();
        $this->assertSame(['M1'], collect($orders->json('data.orders'))->pluck('order_id')->all());
        $this->assertSame('Ao', $orders->json('data.orders.0.product_name'));

        $this->signed('GET', '/api/agent/v1/cashback/orders/O1?channel=zalo&external_id=z1')->assertNotFound();
        $this->signed('GET', '/api/agent/v1/cashback/orders/M1?channel=zalo&external_id=z1')->assertOk()->assertJsonPath('data.items.0.name', 'Ao');

        $bank = $this->signed('GET', '/api/agent/v1/cashback/bank?channel=zalo&external_id=z1')->assertOk();
        $this->assertSame('******6789', $bank->json('data.account_number_masked'));
        $this->assertSame('N***** V** A*', $bank->json('data.account_name_masked'));
        $this->assertStringNotContainsString('0123456789', $bank->getContent());
    }

    #[Test]
    public function suspended_user_link_is_not_served(): void
    {
        $u = $this->makeUser(['email' => 'a@example.com', 'status' => 'suspended']);
        $this->link($u);

        $this->signed('GET', '/api/agent/v1/cashback/wallet?channel=zalo&external_id=z1')->assertNotFound();
    }

    #[Test]
    public function credit_card_endpoints_work_for_linked_user_and_are_audited(): void
    {
        $this->signed('GET', '/api/agent/v1/credit-card/overview?channel=zalo&external_id=z1')->assertNotFound();

        $u = $this->makeUser(['email' => 'a@example.com']);
        $this->link($u);

        $this->signed('GET', '/api/agent/v1/credit-card/overview?channel=zalo&external_id=z1')->assertOk()->assertJsonStructure(['data']);
        $this->signed('GET', '/api/agent/v1/credit-card/categories?channel=zalo&external_id=z1')->assertOk();
        $this->signed('POST', '/api/agent/v1/credit-card/recommend', ['channel' => 'zalo', 'external_id' => 'z1', 'amount' => 1000000, 'category_id' => 999999])->assertNotFound();
        $this->signed('POST', '/api/agent/v1/credit-card/recommend', ['channel' => 'zalo', 'external_id' => 'z1', 'amount' => -1, 'category_id' => 1])->assertStatus(422);

        $this->assertTrue(AgentAuditLog::where('action', 'credit_card.overview')->where('user_id', $u->id)->exists());
    }
}
