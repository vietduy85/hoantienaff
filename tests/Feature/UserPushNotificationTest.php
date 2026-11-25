<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\PushSubscription;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletTransaction;
use App\Services\Notifications\UserNotificationSync;
use App\Services\Notifications\UserPushDispatcher;
use App\Services\Push\WebPushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Thông báo đẩy cho mọi user: bật/tắt thiết bị, đẩy NGAY khi có sự kiện (đơn/ví/rút tiền),
 * KHÔNG đẩy thông báo cũ; thông báo "Cài app" ở chuông cho mọi user.
 */
class UserPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{title: string, body: string, url: string, devices: int}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-24 10:00:00');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Member']);
        Setting::set(Setting::EVENT_NOTICES_ENABLED, 'true');
        Setting::set(Setting::EVENT_NOTICES_SINCE, '2026-11-01 00:00:00');
        config(['pwa.enabled' => true, 'services.webpush.public_key' => 'test-public-key']);

        $test = $this;
        $this->app->instance(WebPushSender::class, new class($test) extends WebPushSender
        {
            public function __construct(private $test) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(Collection $subscriptions, string $title, string $body, string $url): int
            {
                $this->test->recordPush(['title' => $title, 'body' => $body, 'url' => $url, 'devices' => $subscriptions->count()]);

                return $subscriptions->count();
            }
        });
        $this->app->forgetInstance(UserPushDispatcher::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function recordPush(array $push): void
    {
        $this->sent[] = $push;
    }

    private function member(): User
    {
        $user = User::factory()->create(['username' => 'u'.uniqid(), 'created_at' => '2026-01-01 00:00:00']);
        $user->assignRole('Member');

        return $user;
    }

    private function subscribe(User $user, string $at = '2026-11-20 00:00:00'): void
    {
        $sub = PushSubscription::create([
            'user_id' => $user->id, 'endpoint' => 'https://push.example/'.$user->id,
            'endpoint_hash' => hash('sha256', 'https://push.example/'.$user->id),
            'public_key' => 'p', 'auth_token' => 'a',
        ]);
        $sub->forceFill(['created_at' => $at])->save();
    }

    private function item(User $user, array $attrs = []): AffiliateOrderItem
    {
        return AffiliateOrderItem::factory()->create($attrs + [
            'user_id' => $user->id, 'username' => $user->username, 'order_id' => 'ORD1',
            'order_amount' => 100000, 'cashback_amount' => 5000, 'ordered_at' => now()->subDay(),
            'affiliate_status' => 'Đang xử lý', 'shop_name' => 'Shop A',
        ]);
    }

    private function flush(): void
    {
        app(UserPushDispatcher::class)->flush();
    }

    public function test_regular_user_can_enable_test_and_disable_push_on_a_device(): void
    {
        $user = $this->member();
        $payload = ['endpoint' => 'https://push.example/dev1', 'keys' => ['p256dh' => 'p', 'auth' => 'a']];

        $this->actingAs($user)->postJson(route('notifications.push.subscribe'), $payload)->assertOk();
        $this->assertDatabaseHas('push_subscriptions', ['user_id' => $user->id, 'endpoint_hash' => hash('sha256', 'https://push.example/dev1')]);

        $this->actingAs($user)->postJson(route('notifications.push.test'))->assertOk()->assertJson(['ok' => true, 'sent' => 1]);
        $this->assertSame('🔔 Thông báo đã bật', $this->sent[0]['title']);

        $this->actingAs($user)->postJson(route('notifications.push.unsubscribe'), ['endpoint' => 'https://push.example/dev1'])->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_guest_cannot_subscribe(): void
    {
        $this->postJson(route('notifications.push.subscribe'), ['endpoint' => 'https://push.example/x', 'keys' => ['p256dh' => 'p', 'auth' => 'a']])
            ->assertUnauthorized();
    }

    public function test_new_order_is_pushed_right_after_the_import_and_only_once(): void
    {
        $user = $this->member();
        $this->subscribe($user);

        $this->item($user);
        $this->flush();

        $this->assertCount(1, $this->sent);
        $this->assertSame('Đã ghi nhận đơn Shopee #ORD1', $this->sent[0]['title']);
        $this->assertSame(route('orders.show', 'ORD1'), $this->sent[0]['url']);

        // Đồng bộ lại cùng đơn (không đổi trạng thái) ⇒ không đẩy lại.
        $this->item($user, ['item_id' => '2']);
        $this->flush();
        $this->assertCount(1, $this->sent);
    }

    public function test_cancellation_and_cashback_credit_are_pushed(): void
    {
        $user = $this->member();
        $this->subscribe($user);
        $item = $this->item($user);
        app(UserNotificationSync::class)->syncNow($user); // đơn mới đã báo trước đó
        $this->flush();

        $item->update(['affiliate_status' => AffiliateOrderItem::STATUS_CANCELLED]);
        $this->flush();
        $this->assertSame(['Đơn Shopee #ORD1 đã bị hủy'], array_column($this->sent, 'title'));

        WalletTransaction::factory()->create([
            'user_id' => $user->id, 'username' => $user->username, 'status' => 'completed', 'direction' => 'credit',
            'type' => WalletTransaction::TYPE_ADJUSTMENT, 'reference_type' => 'manual', 'amount' => 20000, 'description' => 'Thưởng',
        ]);
        $this->flush();
        $this->assertSame('Ví được cộng 20.000đ', end($this->sent)['title']);
    }

    public function test_old_notifications_are_never_pushed(): void
    {
        $user = $this->member();
        $this->subscribe($user, '2026-11-24 09:00:00');

        // Sự kiện cũ (trước khi bật thông báo / quá vài giờ) chưa từng lên chuông.
        $old = $this->item($user, ['order_id' => 'OLD']);
        $old->forceFill(['created_at' => '2026-11-22 08:00:00'])->saveQuietly();
        $this->flush();
        $this->assertSame([], $this->sent);
        $this->assertTrue(UserNotification::where('user_id', $user->id)->where('kind', 'order_new')->exists());

        // Sự kiện mới phát sinh ⇒ chỉ đẩy đúng sự kiện đó.
        $this->item($user, ['order_id' => 'NEW']);
        $this->flush();
        $this->assertSame(['Đã ghi nhận đơn Shopee #NEW'], array_column($this->sent, 'title'));
    }

    public function test_user_without_device_gets_no_push_and_no_extra_work(): void
    {
        $user = $this->member();
        $this->item($user);
        $this->flush();

        $this->assertSame([], $this->sent);
        $this->assertSame(0, UserNotification::where('user_id', $user->id)->count()); // chuông vẫn dựng khi user mở web
    }

    public function test_every_user_sees_install_app_notice_linking_to_guide_and_it_is_not_pushed(): void
    {
        $user = $this->member();
        $this->subscribe($user);
        app(UserNotificationSync::class)->syncNow($user);

        $row = UserNotification::where('user_id', $user->id)->where('kind', 'app_install')->first();
        $this->assertNotNull($row);
        $this->assertSame(route('guide.show', 'cai-dat-app'), $row->url);

        $this->item($user);
        $this->flush();
        $this->assertSame(['Đã ghi nhận đơn Shopee #ORD1'], array_column($this->sent, 'title'));

        // Sau 30 ngày kể từ khi phát hành không tạo lại nữa.
        Carbon::setTestNow('2026-12-24 10:00:00');
        $other = $this->member();
        app(UserNotificationSync::class)->syncNow($other);
        $this->assertFalse(UserNotification::where('user_id', $other->id)->where('kind', 'app_install')->exists());
    }

    public function test_navigation_has_always_visible_push_tile_and_bell_banner(): void
    {
        $user = $this->member();

        $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="push-tile"', $html);
        $this->assertStringContainsString('data-testid="push-panel"', $html);
        $this->assertStringContainsString('data-testid="bell-push-banner"', $html);
        $this->assertStringContainsString('id="hx-push-config"', $html);
        $this->assertStringContainsString(route('notifications.push.subscribe'), str_replace('\/', '/', $html));
        // Ô "Thông báo" không bị ẩn khi đã cài app (khác ô "Cài ứng dụng").
        $this->assertDoesNotMatchRegularExpression('/data-testid="push-tile"[^>]*installed/', $html);
    }
}
