<?php

namespace Tests\Unit\Services\Traffic;

use App\Services\Traffic\AccessLogParser;
use PHPUnit\Framework\TestCase;

class AccessLogParserTest extends TestCase
{
    private AccessLogParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new AccessLogParser;
    }

    public function test_it_parses_a_common_apache_access_log_line(): void
    {
        $entry = $this->parser->parseLine(
            '127.0.0.1 - - [16/Dec/2026:03:04:05 +0000] "GET /shop HTTP/1.1" 200 1234',
            'Asia/Makassar'
        );

        $this->assertNotNull($entry);
        $this->assertSame('127.0.0.1', $entry['ip']);
        $this->assertSame('GET', $entry['method']);
        $this->assertSame(200, $entry['status']);
        $this->assertNull($entry['host']);
        $this->assertSame('2026-12-16 11:04:05', $entry['timestamp']->format('Y-m-d H:i:s'));
    }

    public function test_it_parses_a_combined_log_line_with_a_vhost_prefix(): void
    {
        $entry = $this->parser->parseLine(
            'eazywear.id:443 103.10.20.30 - - [16/Dec/2026:10:11:12 +0800] "POST /checkout HTTP/1.1" 503 42 "-" "Mozilla/5.0"',
            'Asia/Makassar'
        );

        $this->assertNotNull($entry);
        $this->assertSame('103.10.20.30', $entry['ip']);
        $this->assertSame('eazywear.id', $entry['host']);
        $this->assertSame('POST', $entry['method']);
        $this->assertSame(503, $entry['status']);
    }

    public function test_it_parses_an_absolute_request_target_as_the_hostname(): void
    {
        $entry = $this->parser->parseLine(
            '2001:db8::1 - - [16/Dec/2026:10:11:12 +0800] "GET http://shop.eazywear.id/cart HTTP/1.1" 200 -',
            'Asia/Makassar'
        );

        $this->assertNotNull($entry);
        $this->assertSame('2001:db8::1', $entry['ip']);
        $this->assertSame('shop.eazywear.id', $entry['host']);
        $this->assertSame('GET', $entry['method']);
    }

    public function test_it_returns_null_for_malformed_lines_and_invalid_statuses(): void
    {
        $this->assertNull($this->parser->parseLine(''));
        $this->assertNull($this->parser->parseLine('ini bukan baris access log'));
        $this->assertNull($this->parser->parseLine(
            '127.0.0.1 - - [not-a-date] "GET / HTTP/1.1" 200 -'
        ));
        $this->assertNull($this->parser->parseLine(
            '127.0.0.1 - - [16/Dec/2026:10:11:12 +0800] "GET / HTTP/1.1" 999 -'
        ));
        $this->assertNull($this->parser->parseLine(
            '127.0.0.1 - - [16/Dec/2026:10:11:12 +0800] missing-request 200 -'
        ));
    }
}
