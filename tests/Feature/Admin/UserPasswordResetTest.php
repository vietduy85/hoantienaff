<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserPasswordResetTest extends TestCase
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

    public function test_admin_sees_button_and_resets_password(): void
    {
        $user = User::factory()->create(['email' => 'a@example.com', 'remember_token' => 'old-token']);
        DB::table('password_reset_tokens')->insert(['email' => 'a@example.com', 'token' => 'x', 'created_at' => now()]);

        $this->actingAs($this->admin)->get(route('admin.users.show', $user))
            ->assertOk()->assertSee('data-testid="reset-password"', false);

        $this->actingAs($this->admin)->post(route('admin.users.reset-password', $user), ['password' => 'abc@1234'])
            ->assertRedirect(route('admin.users.show', $user))
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertTrue(Hash::check('abc@1234', $user->password));
        $this->assertNotSame('old-token', $user->remember_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'a@example.com')->count());
    }

    public function test_new_password_lets_user_log_in(): void
    {
        $user = User::factory()->create(['email' => 'b@example.com']);

        $this->actingAs($this->admin)->post(route('admin.users.reset-password', $user), ['password' => 'abc@1234']);
        auth()->logout();

        $this->post('/login', ['login' => 'b@example.com', 'password' => 'abc@1234']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_non_admin_cannot_reset(): void
    {
        $user = User::factory()->create();
        $hash = $user->password;
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $operator->givePermissionTo(Permission::findOrCreate('users.view'));

        $this->actingAs($operator)->post(route('admin.users.reset-password', $user), ['password' => 'abc@1234'])->assertForbidden();
        $this->actingAs($operator)->get(route('admin.users.show', $user))
            ->assertOk()->assertDontSee('data-testid="reset-password"', false);
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_rejects_short_password_other_admin_and_closed_account(): void
    {
        $user = User::factory()->create();
        $hash = $user->password;
        $this->actingAs($this->admin)->post(route('admin.users.reset-password', $user), ['password' => '123'])
            ->assertSessionHasErrors('password');
        $this->assertSame($hash, $user->fresh()->password);

        $otherAdmin = User::factory()->create();
        $otherAdmin->assignRole('Admin');
        $adminHash = $otherAdmin->password;
        $this->actingAs($this->admin)->post(route('admin.users.reset-password', $otherAdmin), ['password' => 'abc@1234'])
            ->assertSessionHas('error');
        $this->assertSame($adminHash, $otherAdmin->fresh()->password);

        $closed = User::factory()->create();
        $closed->forceFill(['closed_at' => now()])->save();
        $closedHash = $closed->password;
        $this->actingAs($this->admin)->post(route('admin.users.reset-password', $closed), ['password' => 'abc@1234'])
            ->assertSessionHas('error');
        $this->assertSame($closedHash, $closed->fresh()->password);
    }
}
