<?php

namespace Tests\Feature;

use App\Models\AdminMessage;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Xoá tài khoản: người dùng gửi yêu cầu (gõ email/username — tài khoản Google không biết mật khẩu),
 * Admin duyệt ⇒ ẩn danh + khoá, KHÔNG xoá dòng users (giữ sổ ví / đơn / lệnh rút).
 */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Operator']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        $this->admin->givePermissionTo(Permission::findOrCreate('users.view'));
    }

    private function googleUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'username' => 'guser',
            'email' => 'guser@example.com',
            'google_id' => 'google-1',
            'password' => Hash::make(Str::random(32)), // như GoogleController: người dùng không biết
            'phone' => '0900000000',
            'zalo' => '0900000000',
            'bank_account_name' => 'NGUYEN VAN A',
            'bank_account_number' => '123456',
            'bank_name' => 'VCB',
            'avatar' => 'https://example.com/a.png',
            'wallet_balance' => 15000,
        ], $attrs));
    }

    private function requested(User $user): User
    {
        $user->forceFill(['deletion_requested_at' => now()])->save();

        return $user;
    }

    public function test_google_user_requests_deletion_by_typing_email_and_can_cancel(): void
    {
        $user = $this->googleUser();

        $this->actingAs($user)->get('/profile')->assertOk()
            ->assertSee('guser@example.com')
            ->assertDontSee('data-testid="deletion-pending"', false);

        $this->actingAs($user)->delete('/profile', ['confirm' => ' GUser@Example.com '])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/')
            ->assertSessionHas('status');
        $this->assertGuest();
        $this->assertNotNull($user->fresh()->deletion_requested_at);
        // Trang "/" (form đăng nhập) hiện thông báo.
        $this->get('/')->assertOk()->assertSee('Đã gửi yêu cầu xoá tài khoản');

        $this->actingAs($user->fresh())->get('/profile')->assertOk()
            ->assertSee('data-testid="deletion-pending"', false)
            ->assertSee('Huỷ yêu cầu xoá');

        $this->actingAs($user->fresh())->post(route('profile.deletion.cancel'))->assertRedirect(route('profile.edit'));
        $this->assertNull($user->fresh()->deletion_requested_at);
    }

    public function test_user_without_email_confirms_with_username(): void
    {
        $user = User::factory()->create(['email' => null, 'username' => 'khongemail']);

        $this->assertSame('khongemail', AccountDeletionService::confirmationValue($user));
        $this->actingAs($user)->delete('/profile', ['confirm' => 'khongemail'])->assertSessionHasNoErrors();
        $this->assertNotNull($user->fresh()->deletion_requested_at);
    }

    public function test_only_admin_can_close_or_reject_and_only_requested_accounts(): void
    {
        $user = $this->googleUser();
        $operator = User::factory()->create();
        $operator->assignRole('Operator');

        $this->actingAs($operator)->post(route('admin.users.close-account', $user))->assertForbidden();
        $this->actingAs($user)->post(route('admin.users.close-account', $user))->assertForbidden();

        // Chưa gửi yêu cầu ⇒ không đóng.
        $this->actingAs($this->admin)->post(route('admin.users.close-account', $user))
            ->assertRedirect(route('admin.users.show', $user))->assertSessionHas('error');
        $this->assertNull($user->fresh()->closed_at);
        $this->assertSame('0900000000', $user->fresh()->phone);

        // Không đóng tài khoản Admin.
        $otherAdmin = $this->requested(User::factory()->create());
        $otherAdmin->assignRole('Admin');
        $this->actingAs($this->admin)->post(route('admin.users.close-account', $otherAdmin))->assertSessionHas('error');
        $this->assertNull($otherAdmin->fresh()->closed_at);
    }

    public function test_admin_close_anonymizes_and_locks_but_keeps_user_row_and_wallet(): void
    {
        $user = $this->requested($this->googleUser());
        PushSubscription::create(['user_id' => $user->id, 'endpoint' => 'https://p/1', 'endpoint_hash' => hash('sha256', 'https://p/1'), 'public_key' => 'k', 'auth_token' => 'a']);

        $this->actingAs($this->admin)->get(route('admin.users.show', $user))->assertOk()
            ->assertSee('data-testid="deletion-request"', false)
            ->assertSee('Ví còn 15.000 đ');

        $this->actingAs($this->admin)->post(route('admin.users.close-account', $user))
            ->assertRedirect(route('admin.users.show', $user))->assertSessionHas('success');

        $fresh = $user->fresh();
        $this->assertNotNull($fresh, 'Không được xoá dòng users (sổ ví cascade theo user).');
        $this->assertNotNull($fresh->closed_at);
        $this->assertSame(AccountDeletionService::CLOSED_NAME, $fresh->name);
        foreach (['phone', 'zalo', 'bank_account_name', 'bank_account_number', 'bank_name', 'avatar', 'google_id', 'remember_token'] as $col) {
            $this->assertNull($fresh->{$col}, $col);
        }
        $this->assertSame('guser@example.com', $fresh->email);
        $this->assertSame('15000.00', (string) $fresh->wallet_balance);
        $this->assertSame(0, PushSubscription::where('user_id', $user->id)->count());

        // Đóng lần nữa ⇒ báo lỗi, không đổi gì.
        $this->actingAs($this->admin)->post(route('admin.users.close-account', $user))->assertSessionHas('error');
    }

    public function test_closed_account_cannot_log_in_any_way(): void
    {
        $user = $this->requested(User::factory()->create(['username' => 'dong', 'email' => 'dong@example.com']));
        app(AccountDeletionService::class)->close($user, $this->admin);

        // Phiên đang mở bị đăng xuất ở request kế tiếp.
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect('/');
        $this->assertGuest();
        $this->get('/')->assertOk()->assertSee('Tài khoản này đã bị xoá theo yêu cầu.');

        // Kể cả đã đặt lại mật khẩu qua email.
        $user->fresh()->forceFill(['password' => Hash::make('matkhau-moi')])->save();
        $this->post('/login', ['login' => 'dong', 'password' => 'matkhau-moi'])->assertSessionHasErrors('login');
        $this->assertGuest();

        // Đăng nhập Google cùng email ⇒ không tạo tài khoản mới (không nhận lại tiền chào mừng).
        Socialite::fake('google', GoogleUser::fake(['id' => 'google-9', 'name' => 'X', 'email' => 'dong@example.com']));
        $this->get('/auth/google/callback')->assertRedirect('/')->assertSessionHas('error');
        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'dong@example.com')->count());
    }

    public function test_admin_reject_clears_request(): void
    {
        $user = $this->requested($this->googleUser());

        $this->actingAs($this->admin)->post(route('admin.users.reject-deletion', $user))->assertSessionHas('success');
        $this->assertNull($user->fresh()->deletion_requested_at);
        $this->assertNull($user->fresh()->closed_at);
    }

    public function test_admin_users_list_shows_pending_requests_and_filter(): void
    {
        $pending = $this->requested($this->googleUser());
        User::factory()->create(['username' => 'binhthuong']);

        $this->actingAs($this->admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('data-testid="pending-deletions"', false)
            ->assertSee('1 yêu cầu xoá tài khoản');

        $this->actingAs($this->admin)->get(route('admin.users.index', ['deletion' => 'requested']))->assertOk()
            ->assertSee($pending->username)
            ->assertDontSee('binhthuong');
    }

    public function test_closed_users_do_not_receive_admin_messages(): void
    {
        $closed = $this->requested(User::factory()->create());
        app(AccountDeletionService::class)->close($closed, $this->admin);
        $open = User::factory()->create();

        $this->actingAs($this->admin)->post(route('admin.messages.store'), [
            'audience' => 'all', 'title' => 'Tin', 'push' => '0',
        ])->assertRedirect();

        $this->assertSame(2, AdminMessage::firstOrFail()->recipient_count); // admin + $open
        $this->assertSame(0, UserNotification::where('user_id', $closed->id)->count());
        $this->assertSame(1, UserNotification::where('user_id', $open->id)->count());
    }
}
