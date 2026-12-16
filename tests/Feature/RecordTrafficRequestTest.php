<?php

namespace Tests\Feature;

use App\Http\Middleware\RecordTrafficRequest;
use App\Services\Traffic\TrafficAnalyticsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CreatesTrafficLogs;
use Tests\TestCase;

class RecordTrafficRequestTest extends TestCase
{
    use CreatesTrafficLogs;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'Asia/Makassar'));
        Cache::flush();

        $this->logPath = $this->makeTrafficLogDirectory()
            .DIRECTORY_SEPARATOR
            .'middleware-access.log';

        config()->set('traffic.source', 'middleware');
        config()->set('traffic.middleware_enabled', true);
        config()->set('traffic.middleware_log_path', $this->logPath);
        config()->set('traffic.auto_discover_server_logs', false);
        config()->set('traffic.cache_ttl', 60);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        $this->cleanupTrafficLogs();

        parent::tearDown();
    }

    public function test_middleware_records_a_real_request_in_a_parseable_dedicated_log(): void
    {
        $request = Request::create('https://eazywear.id/shop?utm_source=test', 'GET');
        $request->headers->set('User-Agent', 'TrafficMiddlewareTest/1.0');

        $response = response('ok', 200);

        (new RecordTrafficRequest)->terminate($request, $response);

        $this->assertFileExists($this->logPath);
        $content = (string) file_get_contents($this->logPath);

        $this->assertStringContainsString(
            'eazywear.id 127.0.0.1 - - [16/Dec/2026:12:00:00 +0800] "GET /shop?utm_source=test HTTP/1.1" 200',
            $content
        );

        $result = $this->app->make(TrafficAnalyticsService::class)->get('1h');

        $this->assertSame(1, $result['metrics']['requests']);
        $this->assertSame(1, $result['metrics']['visitors']);
        $this->assertSame('middleware', $result['meta']['source_type']);
        $this->assertNotNull($result['meta']['limitation']);
    }

    public function test_middleware_does_not_write_when_it_is_disabled(): void
    {
        config()->set('traffic.source', 'access_log');
        config()->set('traffic.middleware_enabled', false);

        $request = Request::create('https://eazywear.id/', 'GET');
        $response = response('ok', 200);

        (new RecordTrafficRequest)->terminate($request, $response);

        $this->assertFileDoesNotExist($this->logPath);
    }

    public function test_middleware_never_throws_when_the_log_path_cannot_be_written(): void
    {
        $blocker = $this->makeTrafficLogDirectory().DIRECTORY_SEPARATOR.'blocker';
        file_put_contents($blocker, 'not a directory');

        config()->set('traffic.middleware_log_path', $blocker.DIRECTORY_SEPARATOR.'child.log');

        $request = Request::create('https://eazywear.id/checkout', 'POST');
        $response = response('ok', 200);

        (new RecordTrafficRequest)->terminate($request, $response);

        $this->assertFileDoesNotExist($blocker.DIRECTORY_SEPARATOR.'child.log');
    }

    public function test_middleware_rotates_the_log_when_it_reaches_the_size_limit(): void
    {
        file_put_contents($this->logPath, str_repeat('x', 100)."\n");
        config()->set('traffic.middleware_max_bytes', 50);

        $request = Request::create('https://eazywear.id/', 'GET');
        $response = response('ok', 200);

        (new RecordTrafficRequest)->terminate($request, $response);

        $this->assertFileExists($this->logPath.'.1');
        $this->assertSame(101, filesize($this->logPath.'.1'));
        $this->assertFileExists($this->logPath);
        $this->assertStringContainsString('"GET / HTTP/1.1" 200', (string) file_get_contents($this->logPath));

        $result = $this->app->make(TrafficAnalyticsService::class)->get('1h');

        $this->assertSame(1, $result['metrics']['requests']);
    }

    public function test_middleware_excludes_admin_requests(): void
    {
        $middleware = new RecordTrafficRequest;

        foreach ([
            'https://eazywear.id/admin',
            'https://eazywear.id/admin/transactions',
            'https://eazywear.id/admin/transactions/payment-alerts',
        ] as $url) {
            $middleware->terminate(
                Request::create($url, 'GET'),
                response('ok', 200)
            );
        }

        $this->assertFileDoesNotExist($this->logPath);
    }

    public function test_middleware_excludes_webhooks_and_doku_notification(): void
    {
        $middleware = new RecordTrafficRequest;

        foreach ([
            'https://eazywear.id/webhooks/biteship',
            'https://eazywear.id/api/doku/notification',
        ] as $url) {
            $middleware->terminate(
                Request::create($url, 'POST'),
                response('ok', 200)
            );
        }

        $this->assertFileDoesNotExist($this->logPath);
    }

    public function test_middleware_still_records_storefront_requests(): void
    {
        $middleware = new RecordTrafficRequest;

        foreach ([
            'https://eazywear.id/shop',
            'https://eazywear.id/checkout',
            'https://eazywear.id/shop/product/jersey',
        ] as $url) {
            $middleware->terminate(
                Request::create($url, 'GET'),
                response('ok', 200)
            );
        }

        $this->assertFileExists($this->logPath);

        $content = (string) file_get_contents($this->logPath);

        $this->assertStringContainsString('GET /shop HTTP/1.1', $content);
        $this->assertStringContainsString('GET /checkout HTTP/1.1', $content);
        $this->assertStringContainsString('GET /shop/product/jersey HTTP/1.1', $content);

        $result = $this->app->make(TrafficAnalyticsService::class)->get('1h');

        $this->assertSame(3, $result['metrics']['requests']);
    }
}
