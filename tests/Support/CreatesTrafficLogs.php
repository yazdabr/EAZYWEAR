<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

trait CreatesTrafficLogs
{
    /** @var list<string> */
    private array $trafficTempDirectories = [];

    protected function makeTrafficLogDirectory(): string
    {
        $directory = storage_path('framework/testing/traffic-'.Str::uuid());
        mkdir($directory, 0777, true);
        $this->trafficTempDirectories[] = $directory;

        return $directory;
    }

    /**
     * @param  list<string>  $lines
     */
    protected function makeTrafficLog(array $lines, string $filename = 'access.log'): string
    {
        $path = $this->makeTrafficLogDirectory().DIRECTORY_SEPARATOR.$filename;
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    protected function accessLogLine(
        string $ip,
        CarbonImmutable $at,
        string $method = 'GET',
        string $path = '/',
        int $status = 200,
        ?string $host = null
    ): string {
        $prefix = $host !== null ? $host.' ' : '';

        return $prefix.$ip
            .' - - ['.$at->format('d/M/Y:H:i:s O').']'
            .' "'.$method.' '.$path.' HTTP/1.1"'
            .' '.$status.' - "-" "TrafficTest/1.0"';
    }

    protected function cleanupTrafficLogs(): void
    {
        foreach ($this->trafficTempDirectories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }

            @rmdir($directory);
        }

        $this->trafficTempDirectories = [];
    }
}
