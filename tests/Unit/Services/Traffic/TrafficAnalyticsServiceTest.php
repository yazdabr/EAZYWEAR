<?php

namespace Tests\Unit\Services\Traffic;

use App\Services\Traffic\Contracts\CountryResolver;
use App\Services\Traffic\TrafficAnalyticsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CreatesTrafficLogs;
use Tests\Support\FakeCountryResolver;
use Tests\TestCase;

class TrafficAnalyticsServiceTest extends TestCase
{
    use CreatesTrafficLogs;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-16 12:00:00', 'Asia/Makassar');
        Carbon::setTestNow($this->now);
        Cache::flush();

        config()->set('traffic.source', 'access_log');
        config()->set('traffic.auto_discover_server_logs', false);
        config()->set('traffic.middleware_enabled', false);
        config()->set('traffic.cache_ttl', 60);
        config()->set('traffic.timezone', 'Asia/Makassar');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        $this->cleanupTrafficLogs();

        parent::tearDown();
    }

    public function test_period_filters_use_the_expected_rolling_windows(): void
    {
        $log = $this->makeTrafficLog([
            $this->accessLogLine('10.0.0.1', $this->now->subMinutes(30)),
            $this->accessLogLine('10.0.0.2', $this->now->subHours(2)),
            $this->accessLogLine('10.0.0.3', $this->now->subDays(3)),
            $this->accessLogLine('10.0.0.4', $this->now->subDays(15)),
            $this->accessLogLine('10.0.0.5', $this->now->subDays(40)),
        ]);

        $analytics = $this->analyticsFor($log);

        $this->assertSame(1, $analytics->get('1h')['metrics']['requests']);
        $this->assertSame(2, $analytics->get('24h')['metrics']['requests']);
        $this->assertSame(3, $analytics->get('7d')['metrics']['requests']);
        $this->assertSame(4, $analytics->get('1mo')['metrics']['requests']);

        $this->assertCount(12, $analytics->get('1h')['chart']['labels']);
        $this->assertCount(24, $analytics->get('24h')['chart']['labels']);
        $this->assertCount(7, $analytics->get('7d')['chart']['labels']);
        $this->assertCount(30, $analytics->get('1mo')['chart']['labels']);
    }

    public function test_it_counts_unique_ips_requests_and_server_errors(): void
    {
        $log = $this->makeTrafficLog([
            $this->accessLogLine('10.0.0.1', $this->now->subMinutes(5), 'GET', '/', 200),
            $this->accessLogLine('10.0.0.1', $this->now->subMinutes(4), 'GET', '/shop', 500),
            $this->accessLogLine('10.0.0.1', $this->now->subMinutes(3), 'POST', '/cart', 503),
            $this->accessLogLine('10.0.0.2', $this->now->subMinutes(2), 'GET', '/cart', 404),
            $this->accessLogLine('10.0.0.3', $this->now->subMinutes(1), 'GET', '/', 499),
        ]);

        $result = $this->analyticsFor($log)->get('1h');

        $this->assertSame(3, $result['metrics']['visitors']);
        $this->assertSame(5, $result['metrics']['requests']);
        $this->assertSame(2, $result['metrics']['server_errors']);
        $this->assertSame(5, array_sum($result['chart']['series']['requests']));
        $this->assertSame(2, array_sum($result['chart']['series']['server_errors']));
    }

    public function test_it_groups_country_ip_method_and_domain_and_sorts_by_requests(): void
    {
        $log = $this->makeTrafficLog([
            $this->accessLogLine('10.0.0.1', $this->now->subMinutes(10), 'GET', '/a', 200, 'a.example.com'),
            $this->accessLogLine('10.0.0.1', $this->now->subMinutes(9), 'POST', '/b', 200, 'a.example.com'),
            $this->accessLogLine('10.0.0.2', $this->now->subMinutes(8), 'GET', '/c', 500, 'b.example.com'),
            $this->accessLogLine('10.0.0.3', $this->now->subMinutes(7), 'DELETE', '/d', 200),
        ]);

        $resolver = new FakeCountryResolver([
            '10.0.0.1' => 'Indonesia',
            '10.0.0.2' => 'Singapore',
            '10.0.0.3' => 'Indonesia',
        ]);

        $result = $this->analyticsFor($log, $resolver)->get('1h');
        $top = $result['top'];

        $this->assertSame('10.0.0.1', $top['ip'][0]['label']);
        $this->assertSame(2, $top['ip'][0]['requests']);
        $this->assertSame(50.0, $top['ip'][0]['percentage']);

        $this->assertSame('Indonesia', $top['country'][0]['label']);
        $this->assertSame(3, $top['country'][0]['requests']);
        $this->assertSame(75.0, $top['country'][0]['percentage']);

        $methodLabels = array_column($top['method'], 'label');
        $this->assertSame(['GET', 'DELETE', 'POST'], $methodLabels);
        $this->assertSame(2, $top['method'][0]['requests']);

        $this->assertSame('a.example.com', $top['domain'][0]['label']);
        $this->assertSame(2, $top['domain'][0]['requests']);
        $this->assertSame(50.0, $top['domain'][0]['percentage']);
    }

    public function test_it_groups_requests_by_method_and_path_without_query_strings(): void
    {
        $log = $this->makeTrafficLog([
            $this->accessLogLine(
                '10.0.0.1',
                $this->now->subMinutes(5),
                'GET',
                '/checkout/payment-status?order=1'
            ),
            $this->accessLogLine(
                '10.0.0.2',
                $this->now->subMinutes(4),
                'GET',
                '/checkout/payment-status?order=2'
            ),
            $this->accessLogLine(
                '10.0.0.3',
                $this->now->subMinutes(3),
                'POST',
                '/checkout'
            ),
        ]);

        $result = $this->analyticsFor($log)->get('1h');
        $paths = $result['top']['path'];

        $this->assertSame('GET /checkout/payment-status', $paths[0]['label']);
        $this->assertSame(2, $paths[0]['requests']);
        $this->assertSame(66.7, $paths[0]['percentage']);

        $this->assertSame('POST /checkout', $paths[1]['label']);
        $this->assertSame(1, $paths[1]['requests']);
        $this->assertSame(33.3, $paths[1]['percentage']);
    }

    public function test_top_lists_show_five_rows_plus_an_accurate_lainnya_row(): void
    {
        $lines = [];

        for ($index = 1; $index <= 12; $index++) {
            $ip = '10.0.1.'.$index;

            for ($request = 0; $request <= $index; $request++) {
                $lines[] = $this->accessLogLine($ip, $this->now->subMinutes(30));
            }
        }

        $result = $this->analyticsFor($this->makeTrafficLog($lines))->get('1h');
        $rows = $result['top']['ip'];

        $this->assertCount(6, $rows);
        $this->assertSame(['10.0.1.12', '10.0.1.11', '10.0.1.10', '10.0.1.9', '10.0.1.8'], array_column(array_slice($rows, 0, 5), 'label'));
        $this->assertSame(13, $rows[0]['requests']);
        $this->assertSame('Lainnya', $rows[5]['label']);
        $this->assertSame(35, $rows[5]['requests']);
        $this->assertSame(38.9, $rows[5]['percentage']);
        $this->assertSame(90, array_sum(array_column($rows, 'requests')));
    }

    public function test_top_lists_do_not_show_lainnya_when_there_are_five_rows_or_fewer(): void
    {
        $lines = [];

        for ($index = 1; $index <= 5; $index++) {
            $lines[] = $this->accessLogLine('10.0.2.'.$index, $this->now->subMinutes(10));
        }

        $result = $this->analyticsFor($this->makeTrafficLog($lines))->get('1h');

        foreach ($result['top'] as $rows) {
            $this->assertLessThanOrEqual(5, count($rows));
            $this->assertNotContains('Lainnya', array_column($rows, 'label'));
        }
    }

    public function test_lainnya_aggregation_applies_to_country_ip_method_path_and_domain(): void
    {
        $lines = [];
        $countryMap = [];
        $methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

        for ($index = 1; $index <= 6; $index++) {
            $ip = '10.0.3.'.$index;
            $country = 'Country '.$index;

            $countryMap[$ip] = $country;
            $lines[] = $this->accessLogLine(
                $ip,
                $this->now->subMinutes(20 - $index),
                $methods[$index - 1],
                '/path-'.$index,
                200,
                'domain-'.$index.'.example.com'
            );
        }

        $result = $this->analyticsFor(
            $this->makeTrafficLog($lines),
            new FakeCountryResolver($countryMap)
        )->get('1h');

        foreach (['country', 'ip', 'method', 'path', 'domain'] as $tab) {
            $rows = $result['top'][$tab];

            $this->assertCount(6, $rows, "Tab {$tab} harus memiliki 5 baris + Lainnya.");
            $this->assertSame('Lainnya', $rows[5]['label'], "Baris terakhir tab {$tab} harus Lainnya.");
            $this->assertSame(1, $rows[5]['requests'], "Total request Lainnya tab {$tab} tidak akurat.");
            $this->assertSame(16.7, $rows[5]['percentage'], "Persentase Lainnya tab {$tab} tidak akurat.");
            $this->assertSame(6, array_sum(array_column($rows, 'requests')));
        }
    }

    public function test_it_handles_an_empty_log_and_missing_log_file(): void
    {
        $emptyLog = $this->makeTrafficLog([]);
        $empty = $this->analyticsFor($emptyLog)->get('24h');

        $this->assertTrue($empty['meta']['available']);
        $this->assertSame(0, $empty['metrics']['visitors']);
        $this->assertSame(0, $empty['metrics']['requests']);
        $this->assertSame(0, $empty['metrics']['server_errors']);
        $this->assertSame([], $empty['top']['ip']);
        $this->assertSame(0, array_sum($empty['chart']['series']['requests']));

        $missingPath = $this->makeTrafficLogDirectory().DIRECTORY_SEPARATOR.'missing.log';
        $missing = $this->analyticsFor($missingPath)->get('24h');

        $this->assertFalse($missing['meta']['available']);
        $this->assertNotNull($missing['meta']['message']);
        $this->assertSame(0, $missing['metrics']['requests']);
    }

    public function test_it_skips_invalid_log_lines_without_failing(): void
    {
        $log = $this->makeTrafficLog([
            'ini bukan baris access log',
            '127.0.0.1 - - [32/Dec/2026:99:99:99 +0800] "GET / HTTP/1.1" 200 -',
            $this->accessLogLine('10.0.0.1', $this->now->subMinutes(5)),
        ]);

        $result = $this->analyticsFor($log)->get('1h');

        $this->assertSame(1, $result['metrics']['requests']);
        $this->assertSame(1, $result['meta']['valid_lines']);
        $this->assertSame(2, $result['meta']['invalid_lines']);
    }

    public function test_it_reads_the_newest_files_first_within_the_total_byte_budget(): void
    {
        $directory = $this->makeTrafficLogDirectory();
        $current = $directory.DIRECTORY_SEPARATOR.'access.log';
        $rotated = $directory.DIRECTORY_SEPARATOR.'access.log.1';

        $newestLine = $this->accessLogLine('10.0.3.2', $this->now->subMinutes(10));
        $olderLine = $this->accessLogLine('10.0.3.1', $this->now->subMinutes(20));

        file_put_contents($current, $newestLine."\n");
        file_put_contents($rotated, $olderLine."\n");

        touch($rotated, $this->now->getTimestamp() - 100);
        touch($current, $this->now->getTimestamp());

        config()->set('traffic.max_bytes_per_file', 1024 * 1024);
        config()->set('traffic.max_total_bytes', strlen($newestLine) + 2);
        config()->set('traffic.max_lines_per_file', 0);

        $result = $this->analyticsFor($current)->get('1h');

        $this->assertSame(1, $result['metrics']['requests']);
        $this->assertSame(1, $result['metrics']['visitors']);
        $this->assertSame('10.0.3.2', $result['top']['ip'][0]['label']);
        $this->assertTrue($result['meta']['truncated']);
    }

    public function test_it_reads_rotated_log_files_when_present(): void
    {
        $directory = $this->makeTrafficLogDirectory();
        $current = $directory.DIRECTORY_SEPARATOR.'access.log';
        $rotated = $directory.DIRECTORY_SEPARATOR.'access.log.1';

        file_put_contents($rotated, $this->accessLogLine('10.0.2.1', $this->now->subMinutes(20))."\n");
        file_put_contents($current, $this->accessLogLine('10.0.2.2', $this->now->subMinutes(10))."\n");

        $result = $this->analyticsFor($current)->get('1h');

        $this->assertSame(2, $result['metrics']['requests']);
        $this->assertSame(2, $result['metrics']['visitors']);
    }

    private function analyticsFor(string $logPath, ?CountryResolver $resolver = null): TrafficAnalyticsService
    {
        config()->set('traffic.log_paths', [$logPath]);
        config()->set('traffic.source', 'access_log');

        $this->app->instance(
            CountryResolver::class,
            $resolver ?? new FakeCountryResolver([], false)
        );

        return $this->app->make(TrafficAnalyticsService::class);
    }
}
