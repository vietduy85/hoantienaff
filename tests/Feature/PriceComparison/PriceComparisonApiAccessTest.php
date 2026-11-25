<?php

namespace Tests\Feature\PriceComparison;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * API so sánh giá /api/price-comparison/* là API thử nghiệm: chỉ Admin/Operator được gọi,
 * BẤT KỂ APP_ENV (máy chủ thật đang chạy APP_ENV=local nên không được dựa vào môi trường).
 *
 * Gọi không kèm keyword để request dừng ở bước validate (422) sau khi qua middleware,
 * nên không có request nào ra siêu thị bên ngoài.
 */
class PriceComparisonApiAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINTS = [
        '/api/price-comparison',
        '/api/price-comparison/coop',
        '/api/price-comparison/bhx',
        '/api/price-comparison/kingfoodmart',
        '/api/price-comparison/winmart',
        '/api/price-comparison/affiliate-search-links',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['Admin', 'Operator', 'Member'] as $role) {
            Role::create(['name' => $role]);
        }
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_guest_is_rejected_even_when_app_env_is_local(): void
    {
        $this->app['env'] = 'local';

        foreach (self::ENDPOINTS as $url) {
            $this->getJson($url)->assertStatus(401);
        }
    }

    public function test_member_is_forbidden(): void
    {
        $member = $this->userWithRole('Member');

        foreach (self::ENDPOINTS as $url) {
            $this->actingAs($member)->getJson($url)->assertStatus(403);
        }
    }

    public function test_admin_and_operator_pass_through_to_validation(): void
    {
        foreach (['Admin', 'Operator'] as $role) {
            $user = $this->userWithRole($role);

            foreach (self::ENDPOINTS as $url) {
                $this->actingAs($user)->getJson($url)->assertStatus(422);
            }
        }
    }
}
