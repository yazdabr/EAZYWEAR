<?php

namespace App\Services\Traffic;

/**
 * Resolves readable traffic log files for the selected source.
 *
 * Server access logs are discovered from TRAFFIC_LOG_PATHS or, when no
 * explicit path is configured, from a small set of common local development
 * and shared-hosting locations. The middleware log is a dedicated file that
 * is never mixed with storage/logs/laravel.log.
 */
class AccessLogLocator
{
    /**
     * @return list<string>
     */
    public function serverLogFiles(): array
    {
        $configured = config('traffic.log_paths', []);

        if (is_array($configured) && $configured !== []) {
            $files = [];

            foreach ($configured as $path) {
                if (is_string($path) && trim($path) !== '') {
                    $files = array_merge($files, $this->expandPath(trim($path)));
                }
            }

            return $this->uniqueReadableFiles($files);
        }

        if (! (bool) config('traffic.auto_discover_server_logs', true)) {
            return [];
        }

        $files = [];

        foreach ($this->defaultCandidates() as $candidate) {
            $files = array_merge($files, $this->expandPath($candidate));
        }

        return $this->uniqueReadableFiles($files);
    }

    /**
     * @return list<string>
     */
    public function middlewareLogFiles(): array
    {
        $path = config('traffic.middleware_log_path');

        if (! is_string($path) || trim($path) === '') {
            return [];
        }

        return $this->uniqueReadableFiles($this->expandPath(trim($path)));
    }

    /**
     * @return list<string>
     */
    private function defaultCandidates(): array
    {
        $base = base_path();
        $candidates = [
            storage_path('logs/access.log'),
            storage_path('logs/*access*.log'),
        ];

        $directories = array_filter([
            dirname($base),
            dirname($base, 2),
            dirname($base, 3),
        ]);

        $seenDirectories = [];

        foreach ($directories as $directory) {
            if (isset($seenDirectories[$directory])) {
                continue;
            }

            $seenDirectories[$directory] = true;

            $candidates[] = $directory.'/logs/*access*.log';
            $candidates[] = $directory.'/logs/*access*';
            $candidates[] = $directory.'/domains/*/logs/*access*.log';
            $candidates[] = $directory.'/domains/*/logs/*access*';
        }

        // Local Windows development stacks (Laragon Apache/Nginx).
        if (PHP_OS_FAMILY === 'Windows') {
            $candidates[] = 'C:/laragon/bin/apache/*/logs/access.log';
            $candidates[] = 'C:/laragon/bin/nginx/*/logs/access.log';
        }

        return $candidates;
    }

    /**
     * @return list<string>
     */
    private function expandPath(string $pattern): array
    {
        if (str_contains($pattern, '*') || str_contains($pattern, '?')) {
            $matches = glob($pattern) ?: [];

            return array_values(array_filter(
                $matches,
                static fn (string $path): bool => is_file($path) && is_readable($path)
            ));
        }

        if (! is_file($pattern) || ! is_readable($pattern)) {
            return [];
        }

        $files = [$pattern];

        // Include rotated siblings for plain access log files.
        if (! str_ends_with(strtolower($pattern), '.gz')) {
            $base = preg_quote($pattern, '#');
            $siblings = glob($pattern.'*') ?: [];

            foreach ($siblings as $sibling) {
                if ($sibling === $pattern || ! is_file($sibling) || ! is_readable($sibling)) {
                    continue;
                }

                if (preg_match('#^'.$base.'(?:[.-]\d{1,4}|\.\d{4}-\d{2}-\d{2}|\.gz)*(?:\.gz)?$#', $sibling)) {
                    $files[] = $sibling;
                }
            }
        }

        return $files;
    }

    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    private function uniqueReadableFiles(array $files): array
    {
        $unique = [];

        foreach ($files as $file) {
            $key = strtolower(str_replace('\\', '/', $file));

            if (isset($unique[$key])) {
                continue;
            }

            if (! is_file($file) || ! is_readable($file)) {
                continue;
            }

            $unique[$key] = $file;
        }

        $result = array_values($unique);

        // Keep at most 31 files per source to bound work on busy servers.
        if (count($result) > 31) {
            usort($result, static fn (string $a, string $b): int => (int) @filemtime($b) <=> (int) @filemtime($a));
            $result = array_slice($result, 0, 31);
        }

        sort($result, SORT_STRING);

        return $result;
    }
}
