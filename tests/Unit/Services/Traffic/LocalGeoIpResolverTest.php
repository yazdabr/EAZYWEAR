<?php

namespace Tests\Unit\Services\Traffic;

use App\Services\Traffic\LocalGeoIpResolver;
use Tests\Support\CreatesTrafficLogs;
use Tests\TestCase;

class LocalGeoIpResolverTest extends TestCase
{
    use CreatesTrafficLogs;

    protected function tearDown(): void
    {
        $this->cleanupTrafficLogs();

        parent::tearDown();
    }

    public function test_it_resolves_ipv4_addresses_from_a_local_csv_database_only(): void
    {
        $directory = $this->makeTrafficLogDirectory();
        $path = $directory.DIRECTORY_SEPARATOR.'ip_ranges.csv';

        file_put_contents($path, implode("\n", [
            'start_ip,end_ip,country_code,country_name',
            '10.0.0.0,10.0.0.255,ID,Indonesia',
            '10.0.1.0,10.0.1.255,SG,Singapore',
        ])."\n");

        $resolver = new LocalGeoIpResolver($path);

        $this->assertTrue($resolver->isAvailable());
        $this->assertSame('Indonesia', $resolver->resolve('10.0.0.42'));
        $this->assertSame('Singapore', $resolver->resolve('10.0.1.1'));
        $this->assertNull($resolver->resolve('10.0.2.1'));
        $this->assertNull($resolver->resolve('2001:db8::1'));
    }

    public function test_it_is_unavailable_when_the_local_database_is_missing(): void
    {
        $resolver = new LocalGeoIpResolver(
            $this->makeTrafficLogDirectory().DIRECTORY_SEPARATOR.'missing.csv'
        );

        $this->assertFalse($resolver->isAvailable());
        $this->assertNull($resolver->resolve('10.0.0.1'));
    }
}
