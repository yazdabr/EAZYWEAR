<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Temporary traffic source for hosting where the server access log is not
 * readable by the Laravel application.
 *
 * Records only real requests that reach Laravel into a dedicated log file
 * (never storage/logs/laravel.log). Writing happens in terminate() after the
 * response has been produced, is best-effort, and never throws so checkout,
 * payment, and other transaction flows are not affected.
 *
 * The emitted line uses the same combined/vhost format understood by
 * AccessLogParser so the analytics service can read it without special cases.
 */
class RecordTrafficRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $this->shouldRecord() || $this->isExcludedRequest($request)) {
            return;
        }

        try {
            $path = (string) config('traffic.middleware_log_path');

            if ($path === '') {
                return;
            }

            $directory = dirname($path);

            if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
                return;
            }

            $timezone = (string) config('traffic.timezone', 'Asia/Makassar');
            $time = now($timezone)->format('d/M/Y:H:i:s O');

            $host = strtolower(rtrim((string) $request->getHost(), '.'));
            $ip = (string) ($request->ip() ?? '-');
            $method = strtoupper($request->method());
            $uri = $this->sanitize($request->getRequestUri());
            $protocol = preg_replace(
                '#^HTTP/#i',
                '',
                $this->sanitize($request->getProtocolVersion())
            ) ?: '1.1';
            $status = $response->getStatusCode();
            $referer = $this->sanitize((string) ($request->headers->get('referer') ?? '-'));
            $agent = $this->sanitize((string) ($request->headers->get('user-agent') ?? '-'));

            $line = sprintf(
                "%s %s - - [%s] \"%s %s HTTP/%s\" %d - \"%s\" \"%s\"\n",
                $host,
                $ip,
                $time,
                $method,
                $uri,
                $protocol,
                $status,
                $referer,
                $agent
            );

            $this->rotateIfNeeded($path);

            @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Traffic recording must never impact the request lifecycle.
        }
    }

    private function isExcludedRequest(Request $request): bool
    {
        $path = trim($request->path(), '/');

        return $path === 'admin'
            || str_starts_with($path, 'admin/')
            || $path === 'webhooks'
            || str_starts_with($path, 'webhooks/')
            || $path === 'api/doku/notification';
    }

    private function shouldRecord(): bool
    {
        return (bool) config('traffic.middleware_enabled', false)
            || (string) config('traffic.source', '') === 'middleware';
    }

    private function rotateIfNeeded(string $path): void
    {
        $maxBytes = max(0, (int) config('traffic.middleware_max_bytes', 0));

        if ($maxBytes === 0 || ! is_file($path)) {
            return;
        }

        $size = (int) @filesize($path);

        if ($size < $maxBytes) {
            return;
        }

        $rotated = $path.'.1';

        // Windows rename() does not replace an existing destination.
        if (is_file($rotated)) {
            @unlink($rotated);
        }

        @rename($path, $rotated);
    }

    private function sanitize(string $value): string
    {
        $value = str_replace(['"', "\r", "\n"], ['%22', ' ', ' '], $value);

        return $value === '' ? '-' : $value;
    }
}
