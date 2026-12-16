<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CreatesTrafficLogs;
use Tests\TestCase;

class AdminTrafficStatsTest extends TestCase
{
    use CreatesTrafficLogs;
    use DatabaseTransactions;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        $now = CarbonImmutable::parse('2026-12-16 12:00:00', 'Asia/Makassar');
        Carbon::setTestNow($now);
        Cache::flush();

        $this->logPath = $this->makeTrafficLog([
            $this->accessLogLine('10.10.0.1', $now->subMinutes(10), 'GET', '/shop', 200, 'eazywear.id'),
            $this->accessLogLine('10.10.0.2', $now->subMinutes(5), 'POST', '/checkout', 500, 'eazywear.id'),
        ]);

        config()->set('traffic.source', 'access_log');
        config()->set('traffic.log_paths', [$this->logPath]);
        config()->set('traffic.auto_discover_server_logs', false);
        config()->set('traffic.middleware_enabled', false);
        config()->set('traffic.cache_ttl', 60);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        $this->cleanupTrafficLogs();

        parent::tearDown();
    }

    public function test_super_admin_and_management_can_access_traffic_panels_and_endpoint(): void
    {
        foreach (['super_admin', 'management'] as $role) {
            $this->actingAs($this->userWithRole($role));

            $dashboard = $this->get(route('admin.dashboard'));
            $dashboard->assertOk();
            $dashboard->assertSee('Statistik Pengunjung Website');
            $dashboard->assertSee('Trafik Tertinggi');
            $dashboard->assertSee('trafficDashboardPayload', false);
            $dashboard->assertSee('Access log server');
            $dashboard->assertDontSee('Data simulasi');

            $this->getJson(route('admin.traffic-stats', ['period' => '1h']))
                ->assertOk()
                ->assertJsonPath('metrics.requests', 2)
                ->assertJsonPath('metrics.visitors', 2)
                ->assertJsonPath('metrics.server_errors', 1)
                ->assertJsonPath('meta.source_type', 'access_log')
                ->assertJsonStructure([
                    'period',
                    'metrics' => ['visitors', 'requests', 'server_errors'],
                    'chart' => ['labels', 'full_labels', 'series' => ['visitors', 'requests', 'server_errors']],
                    'top' => ['country', 'ip', 'method', 'domain'],
                ]);
        }
    }

    public function test_unauthorized_roles_and_guests_cannot_access_traffic_statistics(): void
    {
        foreach (['production', 'reports'] as $role) {
            $this->actingAs($this->userWithRole($role));

            $this->get(route('admin.dashboard'))->assertForbidden();
            $this->getJson(route('admin.traffic-stats', ['period' => '1h']))->assertForbidden();
        }

        auth()->logout();

        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
        $this->getJson(route('admin.traffic-stats', ['period' => '1h']))->assertUnauthorized();
    }

    public function test_traffic_endpoint_rejects_an_unknown_period(): void
    {
        $this->actingAs($this->userWithRole('super_admin'));

        $this->getJson(route('admin.traffic-stats', ['period' => '90d']))
            ->assertStatus(422);
    }

    private function userWithRole(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'email' => $role.'-traffic-test-'.uniqid().'@example.com',
        ]);
    }
}
