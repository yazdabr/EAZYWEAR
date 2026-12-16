<?php

namespace App\Console\Commands;

use App\Services\Traffic\GeoIpDatabaseImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportGeoIpDatabase extends Command
{
    protected $signature = 'traffic:import-geoip
                            {--source= : Direktori berisi file CSV GeoLite2 Country}
                            {--output= : Path database CSV lokal yang dihasilkan}
                            {--binary= : Path database binary lokal yang dihasilkan}';

    protected $description = 'Impor GeoLite2 Country Blocks IPv4/IPv6 ke database GeoIP lokal.';

    public function handle(): int
    {
        $source = (string) ($this->option('source') ?: config(
            'traffic.geoip_source_path',
            storage_path('app/geoip/source')
        ));

        $output = (string) ($this->option('output') ?: config(
            'traffic.geoip_path',
            storage_path('app/geoip/ip_ranges.csv')
        ));

        $binary = (string) ($this->option('binary') ?: config(
            'traffic.geoip_binary_path',
            storage_path('app/geoip/ip_ranges.bin')
        ));

        $this->line('Sumber GeoLite2: '.$source);
        $this->line('Database CSV: '.$output);
        $this->line('Database binary: '.$binary);
        $this->line('Database labels: '.$binary.'.labels');

        try {
            $stats = (new GeoIpDatabaseImporter($source))->import($output, $binary);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->table(['Status', 'Jumlah'], [
            ['Rentang IPv4', $stats['ipv4']],
            ['Rentang IPv6', $stats['ipv6']],
            ['Negara unik', $stats['countries']],
            ['Baris dilewati', $stats['skipped']],
        ]);

        $this->info('Database GeoIP lokal berhasil diperbarui.');

        return self::SUCCESS;
    }
}
