<?php

namespace App\Services\Traffic;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Parses Apache/Nginx/LiteSpeed style access log lines.
 *
 * Supported shapes:
 * - Common:         ip - - [time] "GET /path HTTP/1.1" 200 123
 * - Combined:       ip - - [time] "GET /path HTTP/1.1" 200 123 "-" "Agent"
 * - Combined+vhost: example.com:443 ip - - [time] "GET /path HTTP/1.1" 200 123 "-" "Agent"
 * - Custom extra fields after the standard fields are ignored.
 *
 * Malformed lines return null so a single bad line (or log rotation write)
 * cannot break the dashboard.
 */
class AccessLogParser
{
    /**
     * @return array{timestamp: CarbonImmutable, ip: string, method: string, host: ?string, status: int}|null
     */
    public function parseLine(string $line, string $timezone = 'Asia/Makassar'): ?array
    {
        $line = trim($line);

        if ($line === '') {
            return null;
        }

        $bracketStart = strpos($line, '[');

        if ($bracketStart === false) {
            return null;
        }

        $bracketEnd = strpos($line, ']', $bracketStart);

        if ($bracketEnd === false) {
            return null;
        }

        $prefix = trim(substr($line, 0, $bracketStart));
        $timestampRaw = trim(substr($line, $bracketStart + 1, $bracketEnd - $bracketStart - 1));
        $after = substr($line, $bracketEnd + 1);

        if ($prefix === '' || $timestampRaw === '') {
            return null;
        }

        $prefixTokens = preg_split('/\s+/', $prefix) ?: [];
        $ipIndex = null;
        $ip = null;

        foreach ($prefixTokens as $index => $token) {
            $candidate = trim($token, '[]');

            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $ipIndex = $index;
                $ip = $candidate;
                break;
            }
        }

        if ($ip === null || $ipIndex === null) {
            return null;
        }

        if (! preg_match('/^\s*"((?:\\\\.|[^"\\\\])*)"\s+(\d{3})(?:\s+(\S+))?/', $after, $matches)) {
            return null;
        }

        $status = (int) $matches[2];

        if ($status < 100 || $status > 599) {
            return null;
        }

        $timestamp = $this->parseTimestamp($timestampRaw, $timezone);

        if ($timestamp === null) {
            return null;
        }

        $host = null;

        if ($ipIndex > 0) {
            $hostToken = $prefixTokens[$ipIndex - 1] ?? '';
            $host = $this->normalizeHost($hostToken);
        }

        $request = $matches[1];
        $method = 'UNKNOWN';
        $target = null;

        if ($request !== '' && $request !== '-') {
            if (preg_match('/^([A-Za-z]+)\s+(\S+)(?:\s+HTTP\/[0-9.]+)?$/i', $request, $requestMatches)) {
                $candidateMethod = strtoupper($requestMatches[1]);

                if (preg_match('/^[A-Z]{2,15}$/', $candidateMethod)) {
                    $method = $candidateMethod;
                }

                $target = $requestMatches[2];
            }
        }

        // Absolute-form request targets (proxy requests) carry the hostname.
        // Normalize absolute-form request targets and extract their hostname.
        if (is_string($target) && preg_match('#^https?://#i', $target)) {
            $targetHost = parse_url($target, PHP_URL_HOST);
            $targetPath = parse_url($target, PHP_URL_PATH);

            if (is_string($targetHost) && $targetHost !== '') {
                $host = $this->normalizeHost($targetHost);
            }

            $target = is_string($targetPath) && $targetPath !== ''
                ? $targetPath
                : '/';
        }

        $path = '/';

        if (is_string($target) && $target !== '' && $target !== '-') {
            $parsedPath = parse_url($target, PHP_URL_PATH);

            if (is_string($parsedPath) && $parsedPath !== '') {
                $path = str_starts_with($parsedPath, '/')
                    ? $parsedPath
                    : '/'.$parsedPath;
            }
        }

        return [
            'timestamp' => $timestamp,
            'ip' => $ip,
            'method' => $method,
            'host' => $host,
            'path' => $path,
            'status' => $status,
        ];
    }

    private function parseTimestamp(string $raw, string $timezone): ?CarbonImmutable
    {
        $date = null;

        // Apache/Nginx/LiteSpeed %t format. Keep this strict so malformed
        // dates such as "32/Dec/2026" are skipped instead of being silently
        // normalised into a different day by strtotime().
        foreach (['d/M/Y:H:i:s O', 'j/M/Y:H:i:s O'] as $format) {
            $candidate = DateTimeImmutable::createFromFormat($format, $raw);
            $errors = DateTimeImmutable::getLastErrors();

            $hasWarnings = is_array($errors)
                && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);

            if ($candidate !== false && ! $hasWarnings) {
                $date = $candidate;
                break;
            }
        }

        if ($date === null) {
            return null;
        }

        return CarbonImmutable::instance($date)->setTimezone($timezone);
    }

    private function normalizeHost(string $host): ?string
    {
        $host = trim($host);

        if ($host === '' || $host === '-') {
            return null;
        }

        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        $host = strtolower(rtrim($host, '.'));

        if ($host === '' || ! preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $host)) {
            return null;
        }

        return $host;
    }
}
