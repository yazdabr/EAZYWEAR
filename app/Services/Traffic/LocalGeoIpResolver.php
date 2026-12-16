<?php

namespace App\Services\Traffic;

use App\Services\Traffic\Contracts\CountryResolver;

class LocalGeoIpResolver implements CountryResolver
{
    private const BINARY_MAGIC = 'EAZYIP01';
    private const BINARY_HEADER_SIZE = 16;

    /** @var list<string>|null */
    private ?array $binaryLabels = null;

    /** @var array{ipv4:int, ipv6:int}|null */
    private ?array $binaryCounts = null;

    /** @var array<int, list<string>>|null */
    private ?array $records = null;

    /** @var list<string> */
    private array $csvLabels = [];

    private ?string $version = null;

    private ?bool $binaryAvailable = null;

    public function __construct(
        private readonly string $path,
        private readonly string $binaryPath = ''
    ) {}

    public function isAvailable(): bool
    {
        return $this->isBinaryAvailable() || $this->isCsvAvailable();
    }


    public function version(): string
    {
        if ($this->version !== null) {
            return $this->version;
        }

        if ($this->isBinaryAvailable()) {
            $binaryVersion = $this->fileMetadata($this->binaryPath);
            $labelsVersion = $this->fileMetadata($this->labelsPath());

            // Hash membuat identitas database pendek tanpa kehilangan
            // informasi lokasi file dan metadata perubahan database.
            $identity = hash(
                'sha256',
                $this->binaryPath.':'.$binaryVersion
                .'|'.$this->labelsPath().':'.$labelsVersion
            );

            return $this->version = 'geoip:bin:'.$identity;
        }

        if (! $this->isCsvAvailable()) {
            return 'geoip:unavailable';
        }

        // Pertahankan kompatibilitas versi database CSV lama.
        $algorithm = in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'md5';
        $hash = @hash_file($algorithm, $this->path);

        if (! is_string($hash) || $hash === '') {
            $hash = $this->fileMetadata($this->path);
        }

        return $this->version = 'geoip:'.$this->path.':'.$hash;
    }

    public function resolve(string $ip): ?string
    {
        $ip = trim($ip);

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = @inet_pton($ip);

        if ($packed === false) {
            return null;
        }

        if ($this->isBinaryAvailable()) {
            $result = $this->resolveBinary($packed);

            if ($result !== false) {
                return $result;
            }
        }

        if (! $this->isCsvAvailable()) {
            return null;
        }

        return $this->resolveCsv($packed);
    }

    private function isCsvAvailable(): bool
    {
        return $this->path !== ''
            && is_file($this->path)
            && is_readable($this->path);
    }

    private function isBinaryAvailable(): bool
    {
        if ($this->binaryAvailable !== null) {
            return $this->binaryAvailable;
        }

        return $this->binaryAvailable = $this->validateBinaryFiles();
    }

    private function validateBinaryFiles(): bool
    {
        if ($this->binaryPath === '' || ! is_file($this->binaryPath)
            || ! is_readable($this->binaryPath)
            || ! is_file($this->labelsPath())
            || ! is_readable($this->labelsPath())) {
            return false;
        }

        $handle = @fopen($this->binaryPath, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $header = $this->readBytes($handle, self::BINARY_HEADER_SIZE);

            if (strlen($header) !== self::BINARY_HEADER_SIZE
                || substr($header, 0, 8) !== self::BINARY_MAGIC) {
                return false;
            }

            $counts = unpack('Nipv4/Nipv6', substr($header, 8, 8));

            if (! is_array($counts)) {
                return false;
            }

            $ipv4 = (int) $counts['ipv4'];
            $ipv6 = (int) $counts['ipv6'];

            $expectedSize = self::BINARY_HEADER_SIZE + ($ipv4 * 12) + ($ipv6 * 36);

            if ((int) @filesize($this->binaryPath) !== $expectedSize) {
                return false;
            }

            $labels = json_decode(
                (string) @file_get_contents($this->labelsPath()),
                true
            );

            if (! is_array($labels) || $labels === []) {
                return false;
            }

            foreach ($labels as $label) {
                if (! is_string($label) || $label === '') {
                    return false;
                }
            }

            return true;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return string|false|null
     * false = binary gagal dibaca, null = IP tidak ditemukan.
     */
    private function resolveBinary(string $packed): string|false|null
    {
        if ($this->binaryCounts === null || $this->binaryLabels === null) {
            if (! $this->loadBinaryMetadata()) {
                return false;
            }
        }

        $family = strlen($packed) === 4 ? 4 : 6;
        $addressSize = $family === 4 ? 4 : 16;
        $recordSize = ($addressSize * 2) + 4;
        $count = $this->binaryCounts[$family === 4 ? 'ipv4' : 'ipv6'];

        if ($count === 0) {
            return null;
        }

        $baseOffset = self::BINARY_HEADER_SIZE;

        if ($family === 6) {
            $baseOffset += $this->binaryCounts['ipv4'] * 12;
        }

        $handle = @fopen($this->binaryPath, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $low = 0;
            $high = $count - 1;

            while ($low <= $high) {
                $middle = intdiv($low + $high, 2);
                $offset = $baseOffset + ($middle * $recordSize);

                if (fseek($handle, $offset) !== 0) {
                    return false;
                }

                $record = $this->readBytes($handle, $recordSize);

                if (strlen($record) !== $recordSize) {
                    return false;
                }

                $start = substr($record, 0, $addressSize);
                $end = substr($record, $addressSize, $addressSize);

                if (strcmp($packed, $start) < 0) {
                    $high = $middle - 1;
                } elseif (strcmp($packed, $end) > 0) {
                    $low = $middle + 1;
                } else {
                    $unpacked = unpack(
                        'Nlabel_id',
                        substr($record, $addressSize * 2, 4)
                    );

                    $labelId = $unpacked['label_id'] ?? null;

                    return $labelId !== null
                        ? ($this->binaryLabels[$labelId] ?? false)
                        : false;
                }
            }

            return null;
        } finally {
            fclose($handle);
        }
    }

    private function loadBinaryMetadata(): bool
    {
        $handle = @fopen($this->binaryPath, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $header = $this->readBytes($handle, self::BINARY_HEADER_SIZE);

            if (strlen($header) !== self::BINARY_HEADER_SIZE
                || substr($header, 0, 8) !== self::BINARY_MAGIC) {
                return false;
            }

            $counts = unpack('Nipv4/Nipv6', substr($header, 8, 8));

            $labels = json_decode(
                (string) @file_get_contents($this->labelsPath()),
                true
            );

            if (! is_array($counts) || ! is_array($labels) || $labels === []) {
                return false;
            }

            $this->binaryCounts = [
                'ipv4' => (int) $counts['ipv4'],
                'ipv6' => (int) $counts['ipv6'],
            ];

            $this->binaryLabels = array_values($labels);

            return true;
        } finally {
            fclose($handle);
        }
    }

    private function labelsPath(): string
    {
        return $this->binaryPath.'.labels';
    }

    private function fileMetadata(string $path): string
    {
        clearstatcache(true, $path);

        return (int) @filesize($path).':'.(int) @filemtime($path);
    }

    private function resolveCsv(string $packed): ?string
    {
        $this->loadRanges();

        $family = strlen($packed) === 4 ? 4 : 6;
        $addressSize = $family === 4 ? 4 : 16;
        $records = $this->records[$family] ?? [];

        if ($records === []) {
            return null;
        }

        $low = 0;
        $high = count($records) - 1;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $record = $records[$middle];
            $start = substr($record, 0, $addressSize);
            $end = substr($record, $addressSize, $addressSize);

            if (strcmp($packed, $start) < 0) {
                $high = $middle - 1;
            } elseif (strcmp($packed, $end) > 0) {
                $low = $middle + 1;
            } else {
                $unpacked = unpack(
                    'Nlabel_id',
                    substr($record, $addressSize * 2, 4)
                );

                $labelId = $unpacked['label_id'] ?? null;

                return $labelId !== null
                    ? ($this->csvLabels[$labelId] ?? null)
                    : null;
            }
        }

        return null;
    }

    private function loadRanges(): void
    {
        if ($this->records !== null) {
            return;
        }

        $this->records = [4 => [], 6 => []];
        $this->csvLabels = [];

        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            return;
        }

        $labelIds = [];
        $firstRow = true;

        try {
            while (($row = fgetcsv($handle)) !== false) {
                if (! is_array($row) || count($row) < 3) {
                    $firstRow = false;
                    continue;
                }

                $startIp = trim((string) $row[0]);

                if ($firstRow) {
                    $startIp = ltrim($startIp, "\xEF\xBB\xBF");
                    $firstRow = false;
                }

                $endIp = trim((string) $row[1]);
                $label = trim((string) ($row[3] ?? ''));

                if ($label === '') {
                    $label = trim((string) $row[2]);
                }

                if ($startIp === '' || $endIp === '' || $label === '') {
                    continue;
                }

                $start = @inet_pton($startIp);
                $end = @inet_pton($endIp);

                if ($start === false || $end === false || strlen($start) !== strlen($end)) {
                    continue;
                }

                if (strcmp($end, $start) < 0) {
                    continue;
                }

                $family = strlen($start) === 4 ? 4 : 6;

                if (isset($labelIds[$label])) {
                    $labelId = $labelIds[$label];
                } else {
                    $labelId = count($this->csvLabels);
                    $this->csvLabels[] = $label;
                    $labelIds[$label] = $labelId;
                }

                $this->records[$family][] = $start.$end.pack('N', $labelId);
            }
        } finally {
            fclose($handle);
        }

        foreach ([4, 6] as $family) {
            $records = $this->records[$family];

            if ($records === []) {
                continue;
            }

            $addressSize = $family === 4 ? 4 : 16;

            if ($this->isSorted($records, $addressSize)) {
                continue;
            }

            usort($records, static function (string $a, string $b) use ($addressSize): int {
                $comparison = strcmp(
                    substr($a, 0, $addressSize),
                    substr($b, 0, $addressSize)
                );

                if ($comparison !== 0) {
                    return $comparison;
                }

                return strcmp(
                    substr($a, $addressSize, $addressSize),
                    substr($b, $addressSize, $addressSize)
                );
            });

            $this->records[$family] = $records;
        }
    }

    /**
     * @param list<string> $records
     */
    private function isSorted(array $records, int $addressSize): bool
    {
        $previous = null;

        foreach ($records as $record) {
            $start = substr($record, 0, $addressSize);

            if ($previous !== null && strcmp($start, $previous) < 0) {
                return false;
            }

            $previous = $start;
        }

        return true;
    }

    private function readBytes($handle, int $length): string
    {
        $data = '';

        while (strlen($data) < $length && ! feof($handle)) {
            $chunk = fread($handle, $length - strlen($data));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $data .= $chunk;
        }

        return $data;
    }
}
