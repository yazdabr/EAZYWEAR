<?php

namespace App\Services\Traffic;

use App\Services\Traffic\Contracts\CountryResolver;

/**
 * Fully local GeoIP lookup backed by an optional CSV range database.
 *
 * Expected CSV format (header optional):
 * start_ip,end_ip,country_code[,country_name]
 *
 * Example:
 * 1.0.0.0,1.0.0.255,AU,Australia
 *
 * No network requests are made. IPv6 addresses return null unless the local
 * database contains them (currently IPv4 ranges are supported).
 */
class LocalGeoIpResolver implements CountryResolver
{
    /** @var array<int, array{start:int, end:int, label:string}>|null */
    private ?array $ranges = null;

    public function __construct(private readonly string $path) {}

    public function isAvailable(): bool
    {
        return $this->path !== '' && is_file($this->path) && is_readable($this->path);
    }

    public function version(): string
    {
        if (! $this->isAvailable()) {
            return 'geoip:unavailable';
        }

        return 'geoip:'.$this->path.':'.(int) @filesize($this->path).':'.(int) @filemtime($this->path);
    }

    public function resolve(string $ip): ?string
    {
        if (! $this->isAvailable() || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        $ipLong = ip2long($ip);

        if ($ipLong === false) {
            return null;
        }

        $this->loadRanges();

        if (empty($this->ranges)) {
            return null;
        }

        $low = 0;
        $high = count($this->ranges) - 1;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $range = $this->ranges[$mid];

            if ($ipLong < $range['start']) {
                $high = $mid - 1;
            } elseif ($ipLong > $range['end']) {
                $low = $mid + 1;
            } else {
                return $range['label'];
            }
        }

        return null;
    }

    private function loadRanges(): void
    {
        if ($this->ranges !== null) {
            return;
        }

        $this->ranges = [];
        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            while (($row = fgetcsv($handle)) !== false) {
                if (! is_array($row) || count($row) < 3) {
                    continue;
                }

                $startIp = trim((string) $row[0]);
                $endIp = trim((string) $row[1]);
                $label = trim((string) ($row[3] ?? ''));

                if ($label === '') {
                    $label = trim((string) $row[2]);
                }

                if (filter_var($startIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                    || filter_var($endIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                    || $label === '') {
                    continue;
                }

                $start = ip2long($startIp);
                $end = ip2long($endIp);

                if ($start === false || $end === false || $end < $start) {
                    continue;
                }

                $this->ranges[] = [
                    'start' => $start,
                    'end' => $end,
                    'label' => $label,
                ];
            }
        } finally {
            fclose($handle);
        }

        usort($this->ranges, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
    }
}
