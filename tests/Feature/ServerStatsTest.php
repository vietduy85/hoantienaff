<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ServerStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ServerStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Member']);
    }

    public function test_only_admin_can_read_server_stats_and_sees_the_header_line(): void
    {
        $member = User::factory()->create();
        $member->assignRole('Member');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->get(route('admin.server-stats'))->assertRedirect();
        $this->actingAs($member)->getJson(route('admin.server-stats'))->assertForbidden();
        $this->actingAs($member)->get(route('wallet.index'))->assertOk()->assertDontSee('data-testid="server-stats"', false);

        $this->actingAs($admin)->get(route('wallet.index'))->assertOk()->assertSee('data-testid="server-stats"', false);
        $this->actingAs($admin)->getJson(route('admin.server-stats'))
            ->assertOk()
            ->assertJsonStructure(['cpu_percent', 'ram_used_gb', 'ram_total_gb', 'ram_percent']);
    }

    public function test_snapshot_values_are_within_range_when_readable(): void
    {
        $stats = app(ServerStatsService::class)->snapshot();

        foreach (['cpu_percent', 'ram_percent'] as $key) {
            if ($stats[$key] !== null) {
                $this->assertGreaterThanOrEqual(0, $stats[$key]);
                $this->assertLessThanOrEqual(100, $stats[$key]);
            }
        }
        if ($stats['ram_total_gb'] !== null) {
            $this->assertGreaterThan(0, $stats['ram_total_gb']);
            $this->assertLessThanOrEqual($stats['ram_total_gb'], $stats['ram_used_gb']);
        }
    }
}
