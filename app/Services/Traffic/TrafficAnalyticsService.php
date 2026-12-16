<?php

namespace App\Services\Traffic;

use App\Services\Traffic\Contracts\CountryResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class TrafficAnalyticsService
{
    private const CACHE_VERSION = 'v3';

    public function __construct(
        private readonly AccessLogParser $parser,
        private readonly AccessLogLocator $locator,
        private readonly CountryResolver $countryResolver
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function get(string $period): array
    {
        $periods = config('traffic.periods', []);

        if (! is_array($periods) || ! isset($periods[$period])) {
            throw new InvalidArgumentException("Periode trafik tidak dikenal: {$period}");
        }

        $timezone = (string) config('traffic.timezone', 'Asia/Makassar');
        $source = $this->resolveSource();

        $cacheKey = implode(':', [
            'admin.traffic_stats',
            self::CACHE_VERSION,
            $period,
            $timezone,
            $source['type'],
            md5(implode('|', $source['files'])),
            $this->countryResolver->version(),
        ]);

        $ttl = max(1, (int) config('traffic.cache_ttl', 60));

        return Cache::remember(
            $cacheKey,
            now()->addSeconds($ttl),
            fn (): array => $this->compute($period, $periods[$period], $source, $timezone)
        );
    }

    /**
     * @return array{type: string, files: list<string>, available: bool, label: string, message: ?string, limitation: ?string}
     */
    private function resolveSource(): array
    {
        $configuredSource = (string) config('traffic.source', 'access_log');

        if ($configuredSource === 'auto') {
            $serverFiles = $this->locator->serverLogFiles();

            if ($serverFiles !== []) {
                return $this->serverSourceInfo($serverFiles);
            }

            $middlewareFiles = $this->locator->middlewareLogFiles();

            if ($middlewareFiles !== []) {
                return $this->middlewareSourceInfo($middlewareFiles);
            }

            return $this->serverSourceInfo([]);
        }

        if ($configuredSource === 'middleware') {
            return $this->middlewareSourceInfo($this->locator->middlewareLogFiles());
        }

        return $this->serverSourceInfo($this->locator->serverLogFiles());
    }

    /**
     * @param  list<string>  $files
     * @return array{type: string, files: list<string>, available: bool, label: string, message: ?string, limitation: ?string}
     */
    private function serverSourceInfo(array $files): array
    {
        $available = $files !== [];

        return [
            'type' => 'access_log',
            'files' => $files,
            'available' => $available,
            'label' => 'Access log server',
            'message' => $available
                ? null
                : 'Access log server tidak ditemukan atau tidak dapat dibaca oleh aplikasi. Statistik belum dapat ditampilkan.',
            'limitation' => null,
        ];
    }

    /**
     * @param  list<string>  $files
     * @return array{type: string, files: list<string>, available: bool, label: string, message: ?string, limitation: ?string}
     */
    private function middlewareSourceInfo(array $files): array
    {
        return [
            'type' => 'middleware',
            'files' => $files,
            'available' => true,
            'label' => 'Middleware Laravel (sumber sementara)',
            'message' => null,
            'limitation' => 'Sumber sementara: hanya request yang mencapai Laravel sejak middleware aktif. Request yang ditolak sebelum Laravel (misalnya aturan web server/WAF) dan aset statis tidak tercatat.',
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array{type: string, files: list<string>, available: bool, label: string, message: ?string, limitation: ?string}  $source
     * @return array<string, mixed>
     */
    private function compute(string $period, array $definition, array $source, string $timezone): array
    {
        $now = CarbonImmutable::now($timezone);
        $start = $this->rangeStart($definition, $now);
        $buckets = $this->buildBuckets($definition, $start);

        $bucketCount = count($buckets);
        $bucketVisitors = array_fill(0, $bucketCount, []);
        $bucketRequests = array_fill(0, $bucketCount, 0);
        $bucketErrors = array_fill(0, $bucketCount, 0);

        $uniqueIps = [];
        $requests = 0;
        $serverErrors = 0;

        $byIp = [];
        $byMethod = [];
        $byPath = [];
        $byHost = [];
        $byCountry = [];

        $validLines = 0;
        $invalidLines = 0;
        $entriesInPeriod = 0;
        $formatHasHost = false;
        $truncated = false;
        $unreadableFiles = [];

        $geoipAvailable = $this->countryResolver->isAvailable();
        $countryCache = [];

        $bucketSeconds = max(1, (int) ($definition['bucket_seconds'] ?? 3600));

        $files = $source['files'];
        $maxBytesPerFile = max(0, (int) config('traffic.max_bytes_per_file', 0));
        $maxTotalBytes = max(0, (int) config('traffic.max_total_bytes', 0));
        $remainingBytes = $maxTotalBytes > 0 ? $maxTotalBytes : null;

        // Read the most recently modified logs first so the total byte budget
        // always favours the newest traffic. filemtime() is best-effort; on
        // failure the original order is kept.
        usort($files, static function (string $a, string $b): int {
            $timeComparison = (int) @filemtime($b) <=> (int) @filemtime($a);

            return $timeComparison !== 0 ? $timeComparison : strcmp($a, $b);
        });

        foreach ($files as $file) {
            $fileSize = (int) @filesize($file);

            if ($remainingBytes !== null) {
                if ($remainingBytes <= 0) {
                    $truncated = true;
                    break;
                }

                $byteLimit = $maxBytesPerFile > 0
                    ? min($maxBytesPerFile, $remainingBytes)
                    : $remainingBytes;
            } else {
                $byteLimit = $maxBytesPerFile;
            }

            $result = $this->readFile($file, function (string $line) use (
                $timezone,
                $start,
                $now,
                $bucketSeconds,
                $bucketCount,
                $geoipAvailable,
                &$validLines,
                &$invalidLines,
                &$entriesInPeriod,
                &$formatHasHost,
                &$uniqueIps,
                &$requests,
                &$serverErrors,
                &$bucketVisitors,
                &$bucketRequests,
                &$bucketErrors,
                &$byIp,
                &$byMethod,
                &$byPath,
                &$byHost,
                &$byCountry,
                &$countryCache
            ): void {
                if (trim($line) === '') {
                    return;
                }

                $entry = $this->parser->parseLine($line, $timezone);

                if ($entry === null) {
                    $invalidLines++;

                    return;
                }

                $validLines++;

                if ($entry['host'] !== null) {
                    $formatHasHost = true;
                }

                $timestamp = $entry['timestamp'];

                if ($timestamp->lt($start) || $timestamp->gt($now)) {
                    return;
                }

                $entriesInPeriod++;

                $bucketIndex = intdiv($timestamp->getTimestamp() - $start->getTimestamp(), $bucketSeconds);
                $bucketIndex = max(0, min($bucketCount - 1, $bucketIndex));

                $ip = $entry['ip'];
                $status = $entry['status'];
                $method = $entry['method'];
                $path = $entry['path'];
                $host = $entry['host'];

                $requests++;
                $uniqueIps[$ip] = true;

                $bucketRequests[$bucketIndex]++;
                $bucketVisitors[$bucketIndex][$ip] = true;

                if ($status >= 500 && $status <= 599) {
                    $serverErrors++;
                    $bucketErrors[$bucketIndex]++;
                }

                $byIp[$ip] = ($byIp[$ip] ?? 0) + 1;
                $byMethod[$method] = ($byMethod[$method] ?? 0) + 1;

                $requestLabel = $method.' '.$path;
                $byPath[$requestLabel] = ($byPath[$requestLabel] ?? 0) + 1;

                if ($host !== null) {
                    $byHost[$host] = ($byHost[$host] ?? 0) + 1;
                }

                if ($geoipAvailable) {
                    if (! array_key_exists($ip, $countryCache)) {
                        $countryCache[$ip] = $this->countryResolver->resolve($ip);
                    }

                    $country = $countryCache[$ip];

                    if (is_string($country) && $country !== '') {
                        $byCountry[$country] = ($byCountry[$country] ?? 0) + 1;
                    }
                }
            }, $byteLimit);

            $truncated = $truncated || $result['truncated'];

            if ($remainingBytes !== null) {
                $remainingBytes -= $fileSize > 0 ? min($fileSize, $byteLimit) : $byteLimit;
                $remainingBytes = max(0, $remainingBytes);
            }

            if ($result['error'] !== null) {
                $unreadableFiles[] = basename($file);
            }
        }

        if ($source['files'] === []) {
            $invalidLines = 0;
        }

        $labels = array_column($buckets, 'label');
        $fullLabels = array_column($buckets, 'full_label');

        $hasDomainData = $formatHasHost;
        $domainSupported = $validLines === 0 ? true : $hasDomainData;

        $available = $source['available'] && $unreadableFiles === [];

        $message = $source['message'];

        if ($source['files'] !== [] && $unreadableFiles !== [] && $message === null) {
            $message = 'Sebagian file trafik tidak dapat dibaca: '.implode(', ', $unreadableFiles);
        }

        $periodLabel = (string) ($definition['label'] ?? $period);

        return [
            'period' => $period,
            'period_label' => $periodLabel,
            'metrics' => [
                'visitors' => count($uniqueIps),
                'requests' => $requests,
                'server_errors' => $serverErrors,
            ],
            'chart' => [
                'labels' => $labels,
                'full_labels' => $fullLabels,
                'series' => [
                    'visitors' => array_map('count', $bucketVisitors),
                    'requests' => $bucketRequests,
                    'server_errors' => $bucketErrors,
                ],
            ],
            'top' => [
                'country' => $geoipAvailable ? $this->topList($byCountry, $requests) : [],
                'ip' => $this->topList($byIp, $requests),
                'method' => $this->topList($byMethod, $requests),
                'path' => $this->topList($byPath, $requests),
                'domain' => $this->topList($byHost, $requests),
            ],
            'meta' => [
                'available' => $available,
                'source_type' => $source['type'],
                'source_label' => $source['label'],
                'source_files' => array_values(array_map('basename', $source['files'])),
                'message' => $message,
                'limitation' => $source['limitation'],
                'timezone' => $timezone,
                'geoip_available' => $geoipAvailable,
                'domain_supported' => $domainSupported,
                'truncated' => $truncated,
                'invalid_lines' => $invalidLines,
                'valid_lines' => $validLines,
                'range_start' => $start->toIso8601String(),
                'range_end' => $now->toIso8601String(),
                'generated_at' => $now->toIso8601String(),
                'cache_ttl' => max(1, (int) config('traffic.cache_ttl', 60)),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function rangeStart(array $definition, CarbonImmutable $now): CarbonImmutable
    {
        $amount = max(1, (int) ($definition['amount'] ?? 1));

        return match ($definition['range'] ?? 'hours') {
            'hour' => $now->subHours($amount),
            'hours' => $now->subHours($amount),
            'days' => $now->subDays($amount - 1)->startOfDay(),
            default => $now->subDay(),
        };
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return list<array{label: string, full_label: string, start: CarbonImmutable}>
     */
    private function buildBuckets(array $definition, CarbonImmutable $start): array
    {
        $bucketSeconds = max(1, (int) ($definition['bucket_seconds'] ?? 3600));
        $range = $definition['range'] ?? 'hours';

        $count = match ($range) {
            'hour' => 12,
            'hours' => 24,
            'days' => max(1, (int) ($definition['amount'] ?? 30)),
            default => 24,
        };

        $buckets = [];

        for ($i = 0; $i < $count; $i++) {
            $bucketStart = $start->addSeconds($i * $bucketSeconds);

            if ($range === 'days') {
                $label = $bucketStart->locale('id')->translatedFormat('d M');
                $fullLabel = $bucketStart->locale('id')->translatedFormat('l, d F Y');
            } elseif ($range === 'hours') {
                $label = $bucketStart->format('H:i');
                $fullLabel = $bucketStart->locale('id')->translatedFormat('d M Y, H:i');
            } else {
                $label = $bucketStart->format('H:i');
                $fullLabel = $bucketStart->locale('id')->translatedFormat('d M Y, H:i');
            }

            $buckets[] = [
                'label' => $label,
                'full_label' => $fullLabel,
                'start' => $bucketStart,
            ];
        }

        return $buckets;
    }

    /**
     * @param  callable(string): void  $handler
     * @return array{truncated: bool, error: ?string}
     */
    private function readFile(string $path, callable $handler, ?int $byteLimit = null): array
    {
        $truncated = false;
        $error = null;

        $maxBytes = $byteLimit ?? max(0, (int) config('traffic.max_bytes_per_file', 0));
        $maxLines = max(0, (int) config('traffic.max_lines_per_file', 0));
        $isGzip = str_ends_with(strtolower($path), '.gz');

        if ($isGzip) {
            $handle = @gzopen($path, 'rb');

            if ($handle === false) {
                return ['truncated' => false, 'error' => 'unreadable'];
            }

            try {
                $lines = 0;
                $read = 0;
                $buffer = '';

                while (! gzeof($handle)) {
                    $chunkSize = 65536;

                    if ($maxBytes > 0) {
                        $remaining = $maxBytes - $read;

                        if ($remaining <= 0) {
                            $truncated = true;
                            break;
                        }

                        $chunkSize = min($chunkSize, $remaining);
                    }

                    $chunk = gzread($handle, $chunkSize);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    $read += strlen($chunk);
                    $buffer .= $chunk;

                    while (($newline = strpos($buffer, "\n")) !== false) {
                        $line = substr($buffer, 0, $newline + 1);
                        $buffer = substr($buffer, $newline + 1);
                        $lines++;

                        if ($maxLines > 0 && $lines > $maxLines) {
                            $truncated = true;
                            break 2;
                        }

                        $handler($line);
                    }

                    if ($maxBytes > 0 && $read >= $maxBytes) {
                        $truncated = ! gzeof($handle);
                        break;
                    }
                }

                // A complete final line without a trailing newline is valid.
                if (! $truncated && $buffer !== '') {
                    $handler($buffer);
                }
            } finally {
                gzclose($handle);
            }

            return ['truncated' => $truncated, 'error' => null];
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return ['truncated' => false, 'error' => 'unreadable'];
        }

        try {
            $size = (int) (@filesize($path) ?: 0);

            if ($maxBytes > 0 && $size > $maxBytes) {
                if (fseek($handle, $size - $maxBytes) === 0) {
                    // Discard the partial first line after seeking.
                    fgets($handle);
                    $truncated = true;
                }
            }

            $lines = 0;

            while (($line = fgets($handle)) !== false) {
                $lines++;

                if ($maxLines > 0 && $lines > $maxLines) {
                    $truncated = true;
                    break;
                }

                $handler($line);
            }
        } finally {
            fclose($handle);
        }

        return ['truncated' => $truncated, 'error' => null];
    }

    /**
     * @param  array<string, int>  $counts
     * @return list<array{label: string, requests: int, percentage: float}>
     */
    private function topList(array $counts, int $totalRequests): array
    {
        uksort($counts, static function (string|int $a, string|int $b) use ($counts): int {
            $countComparison = $counts[$b] <=> $counts[$a];

            if ($countComparison !== 0) {
                return $countComparison;
            }

            return strcasecmp((string) $a, (string) $b);
        });

        $rows = [];

        foreach (array_slice($counts, 0, 5, true) as $label => $count) {
            $rows[] = [
                'label' => (string) $label,
                'requests' => (int) $count,
                'percentage' => $totalRequests > 0
                    ? round(((int) $count / $totalRequests) * 100, 1)
                    : 0.0,
            ];
        }

        $remaining = array_slice($counts, 5, null, true);

        if ($remaining !== []) {
            $remainingRequests = array_sum($remaining);

            $rows[] = [
                'label' => 'Lainnya',
                'requests' => (int) $remainingRequests,
                'percentage' => $totalRequests > 0
                    ? round(($remainingRequests / $totalRequests) * 100, 1)
                    : 0.0,
            ];
        }

        return $rows;
    }
}
