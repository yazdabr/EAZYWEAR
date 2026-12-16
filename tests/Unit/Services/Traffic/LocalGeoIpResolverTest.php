<?php

namespace Tests\Unit\Services\Traffic;

use App\Services\Traffic\Contracts\CountryResolver;
use App\Services\Traffic\GeoIpDatabaseImporter;
use App\Services\Traffic\LocalGeoIpResolver;
use App\Services\Traffic\TrafficAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CreatesTrafficLogs;
use Tests\TestCase;

class LocalGeoIpResolverTest extends TestCase
{
    use CreatesTrafficLogs;

    protected function tearDown(): void
    {
        Cache::flush();
        $this->cleanupTrafficLogs();

        parent::tearDown();
    }

    public function test_legacy_csv_format_still_resolves_ipv4_addresses(): void
    {
        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
            '10.0.1.0,10.0.1.255,SG,Singapore',
        ]);

        $resolver = new LocalGeoIpResolver($path);

        $this->assertTrue($resolver->isAvailable());
        $this->assertSame('Indonesia', $resolver->resolve('10.0.0.42'));
        $this->assertSame('Singapore', $resolver->resolve('10.0.1.1'));
    }

    public function test_legacy_three_column_csv_uses_the_country_code_as_label(): void
    {
        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code',
            '10.0.0.0,10.0.0.255,ID',
        ]);

        $resolver = new LocalGeoIpResolver($path);

        $this->assertSame('ID', $resolver->resolve('10.0.0.1'));
    }

    public function test_it_resolves_ipv4_and_ipv6_ranges(): void
    {
        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
            '2001:db8::,2001:db8:ffff:ffff:ffff:ffff:ffff:ffff,SG,Singapore',
        ]);

        $resolver = new LocalGeoIpResolver($path);

        $this->assertSame('Indonesia', $resolver->resolve('10.0.0.1'));
        $this->assertSame('Singapore', $resolver->resolve('2001:db8::1'));
        $this->assertSame(
            'Singapore',
            $resolver->resolve('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff')
        );
    }

    public function test_it_returns_null_for_addresses_outside_known_ranges(): void
    {
        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
            '2001:db8::,2001:db8:ffff:ffff:ffff:ffff:ffff:ffff,SG,Singapore',
        ]);

        $resolver = new LocalGeoIpResolver($path);

        $this->assertNull($resolver->resolve('10.0.1.1'));
        $this->assertNull($resolver->resolve('2001:db9::1'));
    }

    public function test_it_returns_null_for_invalid_ip_addresses(): void
    {
        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
        ]);

        $resolver = new LocalGeoIpResolver($path);

        foreach (['', 'not-an-ip', '999.1.1.1', '2001:db8:::1'] as $ip) {
            $this->assertNull($resolver->resolve($ip), "IP tidak valid harus null: {$ip}");
        }
    }

    public function test_it_is_unavailable_when_the_local_database_is_missing(): void
    {
        $resolver = new LocalGeoIpResolver(
            $this->makeTrafficLogDirectory().DIRECTORY_SEPARATOR.'missing.csv'
        );

        $this->assertFalse($resolver->isAvailable());
        $this->assertSame('geoip:unavailable', $resolver->version());
        $this->assertNull($resolver->resolve('10.0.0.1'));
    }

    public function test_version_changes_when_the_database_content_changes(): void
    {
        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
        ]);

        $firstVersion = (new LocalGeoIpResolver($path))->version();

        file_put_contents($path, implode("\n", [
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,SG,Singapore',
        ])."\n");

        clearstatcache(true, $path);

        $secondVersion = (new LocalGeoIpResolver($path))->version();

        $this->assertNotSame($firstVersion, $secondVersion);
        $this->assertStringContainsString($path, $secondVersion);
    }

    public function test_adjacent_ranges_do_not_bleed_into_each_other(): void
    {
        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code,country_name',
            '10.0.1.0,10.0.1.255,SG,Singapore',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
        ]);

        $resolver = new LocalGeoIpResolver($path);

        $this->assertSame('Indonesia', $resolver->resolve('10.0.0.0'));
        $this->assertSame('Indonesia', $resolver->resolve('10.0.0.255'));
        $this->assertSame('Singapore', $resolver->resolve('10.0.1.0'));
        $this->assertSame('Singapore', $resolver->resolve('10.0.1.255'));
    }

    public function test_importer_maps_blocks_to_locations_and_skips_unmapped_rows(): void
    {
        $directory = $this->makeTrafficLogDirectory();
        $output = $directory.DIRECTORY_SEPARATOR.'ip_ranges.csv';

        $this->writeGeoIpSource(
            $directory,
            [
                'geoname_id,locale_code,continent_code,continent_name,country_iso_code,country_name,is_in_european_union',
                '1,en,AS,Asia,ID,Indonesia,0',
                '2,en,AS,Asia,SG,Singapore,0',
                '3,en,NA,North America,US,United States,0',
            ],
            [
                'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
                '10.0.1.0/24,,2,,0,0,',
                '10.0.0.0/24,1,,,0,0,',
                '10.0.2.0/24,999,3,,0,0,',
                '10.0.3.0/24,999,999,,0,0,',
            ],
            [
                'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
                '2001:db8::/32,2,,,0,0,',
            ]
        );

        $stats = (new GeoIpDatabaseImporter($directory))->import($output);

        $this->assertSame(3, $stats['ipv4']);
        $this->assertSame(1, $stats['ipv6']);
        $this->assertSame(3, $stats['countries']);
        $this->assertSame(1, $stats['skipped']);

        $rows = $this->readCsv($output);
        $this->assertSame(['start_ip', 'end_ip', 'country_code', 'country_name'], $rows[0]);
        $this->assertSame(['10.0.0.0', '10.0.0.255', 'ID', 'Indonesia'], $rows[1]);
        $this->assertSame(['10.0.1.0', '10.0.1.255', 'SG', 'Singapore'], $rows[2]);
        $this->assertSame(['10.0.2.0', '10.0.2.255', 'US', 'United States'], $rows[3]);
        $this->assertSame(['2001:db8::', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', 'SG', 'Singapore'], $rows[4]);

        $resolver = new LocalGeoIpResolver($output);
        $this->assertSame('Indonesia', $resolver->resolve('10.0.0.1'));
        $this->assertSame('Singapore', $resolver->resolve('10.0.1.1'));
        $this->assertSame('United States', $resolver->resolve('10.0.2.1'));
        $this->assertNull($resolver->resolve('10.0.3.1'));
    }


public function test_importer_writes_binary_database_and_resolves_ipv4_ipv6(): void
{
    $directory = $this->makeTrafficLogDirectory();
    $output = $directory.DIRECTORY_SEPARATOR.'ip_ranges.csv';
    $binary = $directory.DIRECTORY_SEPARATOR.'ip_ranges.bin';

    $this->writeGeoIpSource(
        $directory,
        [
            'geoname_id,locale_code,continent_code,continent_name,country_iso_code,country_name,is_in_european_union',
            '1,en,AS,Asia,ID,Indonesia,0',
            '2,en,AS,Asia,SG,Singapore,0',
        ],
        [
            'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
            '10.0.1.0/24,,2,,0,0,',
            '10.0.0.0/24,1,,,0,0,',
        ],
        [
            'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
            '2001:db8::/32,2,,,0,0,',
        ]
    );

    $stats = (new GeoIpDatabaseImporter($directory))->import($output, $binary);

    $this->assertSame(2, $stats['ipv4']);
    $this->assertSame(1, $stats['ipv6']);
    $this->assertFileExists($output);
    $this->assertFileExists($binary);
    $this->assertFileExists($binary.'.labels');

    $resolver = new LocalGeoIpResolver($output, $binary);

    $this->assertTrue($resolver->isAvailable());
    $this->assertSame('Indonesia', $resolver->resolve('10.0.0.1'));
    $this->assertSame('Singapore', $resolver->resolve('10.0.1.1'));
    $this->assertSame('Singapore', $resolver->resolve('2001:db8::1'));
    $this->assertNull($resolver->resolve('10.0.2.1'));
}

public function test_resolver_falls_back_to_csv_when_binary_is_missing(): void
{
    $path = $this->writeDatabase([
        'start_ip,end_ip,country_code,country_name',
        '10.0.0.0,10.0.0.255,ID,Indonesia',
    ]);

    $resolver = new LocalGeoIpResolver(
        $path,
        dirname($path).DIRECTORY_SEPARATOR.'missing.bin'
    );

    $this->assertTrue($resolver->isAvailable());
    $this->assertSame('Indonesia', $resolver->resolve('10.0.0.1'));
}

public function test_resolver_falls_back_to_csv_when_binary_is_corrupt(): void
{
    $path = $this->writeDatabase([
        'start_ip,end_ip,country_code,country_name',
        '10.0.0.0,10.0.0.255,ID,Indonesia',
    ]);

    $binary = dirname($path).DIRECTORY_SEPARATOR.'ip_ranges.bin';

    file_put_contents($binary, 'INVALID-BINARY');
    file_put_contents($binary.'.labels', '[]');

    $resolver = new LocalGeoIpResolver($path, $binary);

    $this->assertTrue($resolver->isAvailable());
    $this->assertSame('Indonesia', $resolver->resolve('10.0.0.1'));
}

    public function test_importer_converts_ipv4_and_ipv6_cidr_to_inclusive_ranges(): void
    {
        $directory = $this->makeTrafficLogDirectory();
        $output = $directory.DIRECTORY_SEPARATOR.'ip_ranges.csv';

        $this->writeGeoIpSource(
            $directory,
            [
                'geoname_id,locale_code,continent_code,continent_name,country_iso_code,country_name,is_in_european_union',
                '1,en,AS,Asia,ID,Indonesia,0',
                '2,en,AS,Asia,SG,Singapore,0',
            ],
            [
                'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
                '192.0.2.0/24,1,,,0,0,',
                '198.51.100.0/23,1,,,0,0,',
            ],
            [
                'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
                '2001:db8::/32,2,,,0,0,',
            ]
        );

        (new GeoIpDatabaseImporter($directory))->import($output);

        $rows = $this->readCsv($output);

        $this->assertSame(['192.0.2.0', '192.0.2.255', 'ID', 'Indonesia'], $rows[1]);
        $this->assertSame(['198.51.100.0', '198.51.101.255', 'ID', 'Indonesia'], $rows[2]);
        $this->assertSame(['2001:db8::', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', 'SG', 'Singapore'], $rows[3]);
    }

    public function test_importer_sorts_ranges_by_family_and_binary_address(): void
    {
        $directory = $this->makeTrafficLogDirectory();
        $output = $directory.DIRECTORY_SEPARATOR.'ip_ranges.csv';

        $this->writeGeoIpSource(
            $directory,
            [
                'geoname_id,locale_code,continent_code,continent_name,country_iso_code,country_name,is_in_european_union',
                '1,en,AS,Asia,ID,Indonesia,0',
            ],
            [
                'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
                '10.0.2.0/24,1,,,0,0,',
                '10.0.0.0/24,1,,,0,0,',
                '10.0.1.0/24,1,,,0,0,',
            ],
            [
                'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider,is_anycast',
                '2001:db8:2::/48,1,,,0,0,',
                '2001:db8::/48,1,,,0,0,',
            ]
        );

        (new GeoIpDatabaseImporter($directory))->import($output);

        $starts = array_map(
            static fn (array $row): string => $row[0],
            array_slice($this->readCsv($output), 1)
        );

        $this->assertSame([
            '10.0.0.0',
            '10.0.1.0',
            '10.0.2.0',
            '2001:db8::',
            '2001:db8:2::',
        ], $starts);
    }

    public function test_traffic_analytics_cache_is_invalidated_when_geoip_database_changes(): void
    {
        Cache::flush();

        $now = CarbonImmutable::now('Asia/Makassar');
        $log = $this->makeTrafficLog([
            $this->accessLogLine('10.0.0.1', $now),
        ]);

        config()->set('traffic.source', 'access_log');
        config()->set('traffic.auto_discover_server_logs', false);
        config()->set('traffic.middleware_enabled', false);
        config()->set('traffic.log_paths', [$log]);
        config()->set('traffic.timezone', 'Asia/Makassar');
        config()->set('traffic.cache_ttl', 60);

        $path = $this->writeDatabase([
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
        ]);

        $this->app->instance(CountryResolver::class, new LocalGeoIpResolver($path));
        $first = $this->app->make(TrafficAnalyticsService::class)->get('1h');

        $this->assertSame('Indonesia', $first['top']['country'][0]['label']);

        file_put_contents($path, implode("\n", [
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,SG,Singapore',
        ])."\n");

        clearstatcache(true, $path);

        $this->app->instance(CountryResolver::class, new LocalGeoIpResolver($path));
        $second = $this->app->make(TrafficAnalyticsService::class)->get('1h');

        $this->assertSame('Singapore', $second['top']['country'][0]['label']);
    }

    /**
     * @param  list<string>  $lines
     */
    private function writeDatabase(array $lines): string
    {
        $path = $this->makeTrafficLogDirectory().DIRECTORY_SEPARATOR.'ip_ranges.csv';
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    /**
     * @param  list<string>  $locations
     * @param  list<string>  $ipv4
     * @param  list<string>  $ipv6
     */
    private function writeGeoIpSource(string $directory, array $locations, array $ipv4, array $ipv6): void
    {
        file_put_contents(
            $directory.DIRECTORY_SEPARATOR.'GeoLite2-Country-Locations-en.csv',
            implode("\n", $locations)."\n"
        );

        file_put_contents(
            $directory.DIRECTORY_SEPARATOR.'GeoLite2-Country-Blocks-IPv4.csv',
            implode("\n", $ipv4)."\n"
        );

        file_put_contents(
            $directory.DIRECTORY_SEPARATOR.'GeoLite2-Country-Blocks-IPv6.csv',
            implode("\n", $ipv6)."\n"
        );
    }

    /**
     * @return list<list<string|null>>
     */
    private function readCsv(string $path): array
    {
        $rows = [];
        $handle = fopen($path, 'rb');

        try {
            while (($row = fgetcsv($handle)) !== false) {
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }
}
