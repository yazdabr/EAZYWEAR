<?php

$appEnv = env('APP_ENV', 'production');

return [

    /*
    |--------------------------------------------------------------------------
    | Traffic Data Source
    |--------------------------------------------------------------------------
    |
    | "access_log" reads server access logs (Apache/Nginx/LiteSpeed) and is
    | the preferred source because it includes every request handled by the
    | web server. "middleware" reads the dedicated request log written by
    | App\Http\Middleware\RecordTrafficRequest (temporary source for hosts
    | where the server access log is not readable by the application).
    |
    | Local development defaults to the local server access log. Production
    | defaults to the middleware log until the Hostinger access log path is
    | configured and verified. Set TRAFFIC_SOURCE=access_log on Hostinger
    | after TRAFFIC_LOG_PATHS points to a readable access log file.
    |
    */

    'source' => env('TRAFFIC_SOURCE') ?: ($appEnv === 'production' ? 'middleware' : 'access_log'),

    // Enable/disable the Laravel recording middleware. It is automatically
    // active when TRAFFIC_SOURCE=middleware.
    'middleware_enabled' => (bool) env('TRAFFIC_MIDDLEWARE_ENABLED', false),

    // Dedicated structured request log written by the middleware. This is
    // NOT storage/logs/laravel.log and only contains HTTP request records.
    'middleware_log_path' => env('TRAFFIC_MIDDLEWARE_LOG')
        ?: storage_path('app/traffic/middleware-access.log'),

    // Keep the temporary middleware log bounded. When the file reaches this
    // size it is rotated to "<path>.1" (best-effort, one generation).
    'middleware_max_bytes' => max(0, (int) env('TRAFFIC_MIDDLEWARE_MAX_BYTES', 50 * 1024 * 1024)),

    // Comma separated paths to Apache/Nginx/LiteSpeed access logs. Paths may
    // contain glob wildcards (for example: /home/user/logs/*access*.log).
    'log_paths' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRAFFIC_LOG_PATHS', ''))
    ), static fn (string $path): bool => $path !== '')),

    // When TRAFFIC_LOG_PATHS is empty, look for a handful of common local
    // development and shared-hosting access log locations.
    'auto_discover_server_logs' => (bool) env('TRAFFIC_AUTO_DISCOVER', true),

    'timezone' => env('TRAFFIC_TIMEZONE', 'Asia/Makassar'),

    'default_period' => '24h',

    // Seconds to cache the aggregated result per period.
    'cache_ttl' => max(1, (int) env('TRAFFIC_CACHE_TTL', 60)),

    // Safety limits so one dashboard request never reads an unbounded log.
    // For plain files larger than max_bytes_per_file the newest bytes are
    // read (aligned to the next complete line) and the UI reports truncation.
    'max_bytes_per_file' => max(0, (int) env('TRAFFIC_MAX_BYTES_PER_FILE', 50 * 1024 * 1024)),
    // Total bytes read across all rotated files for one aggregation. Newest
    // files are read first, so older history is dropped first on busy servers.
    'max_total_bytes' => max(0, (int) env('TRAFFIC_MAX_TOTAL_BYTES', 100 * 1024 * 1024)),
    'max_lines_per_file' => max(0, (int) env('TRAFFIC_MAX_LINES_PER_FILE', 1000000)),

    // Optional local GeoIP database in CSV format:
    // start_ip,end_ip,country_code,country_name
    // Both IPv4 and IPv6 ranges are supported. No external lookup service is
    // used. When the file is not present the country tab shows an explicit
    // unavailable empty state. Generate/refresh it with:
    // php artisan traffic:import-geoip
    'geoip_path' => env('TRAFFIC_GEOIP_PATH') ?: storage_path('app/geoip/ip_ranges.csv'),

    'geoip_binary_path' => env('TRAFFIC_GEOIP_BINARY_PATH')
    ?: storage_path('app/geoip/ip_ranges.bin'),

    // Directory containing the GeoLite2 Country CSV source files used by the
    // import command (Blocks IPv4, Blocks IPv6, and Locations English).
    'geoip_source_path' => env('TRAFFIC_GEOIP_SOURCE_PATH') ?: storage_path('app/geoip/source'),

    'periods' => [
        '1h' => [
            'label' => 'Sejam terakhir',
            'range' => 'hour',
            'amount' => 1,
            'bucket_seconds' => 300,
        ],
        '24h' => [
            'label' => '24 jam',
            'range' => 'hours',
            'amount' => 24,
            'bucket_seconds' => 3600,
        ],
        '7d' => [
            'label' => '7 hari',
            'range' => 'days',
            'amount' => 7,
            'bucket_seconds' => 86400,
        ],
        '1mo' => [
            'label' => '1 bulan',
            'range' => 'days',
            'amount' => 30,
            'bucket_seconds' => 86400,
        ],
    ],

];
