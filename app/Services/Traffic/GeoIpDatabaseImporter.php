<?php

namespace App\Services\Traffic;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Imports the MaxMind GeoLite2 Country CSV files into the compact local
 * database used by LocalGeoIpResolver.
 *
 * Source files (inside the source directory):
 * - GeoLite2-Country-Blocks-IPv4.csv
 * - GeoLite2-Country-Blocks-IPv6.csv
 * - GeoLite2-Country-Locations-en.csv
 *
 * The generated database keeps the historical CSV layout:
 * start_ip,end_ip,country_code,country_name
 *
 * Records are written to temporary binary files and sorted in bounded chunks
 * so importing the full GeoLite2 dataset does not require keeping ~1 million
 * rows in PHP memory at once.
 */
class GeoIpDatabaseImporter
{
    private const CHUNK_RECORDS = 50000;

    /** @var array<string, array{code:string, name:string}> */
    private array $locations = [];

    /** @var list<array{code:string, name:string}> */
    private array $countries = [];

    /** @var array<string, int> */
    private array $countryIds = [];

    private int $skipped = 0;

    public function __construct(private readonly string $sourceDirectory) {}

    /**
     * @return array{ipv4:int, ipv6:int, countries:int, skipped:int}
     */
    public function import(string $outputPath, ?string $binaryOutputPath = null): array
    {
        $sourceDirectory = rtrim($this->sourceDirectory, '/\\');

        if ($sourceDirectory === '' || ! is_dir($sourceDirectory)) {
            throw new RuntimeException("Direktori sumber GeoLite2 tidak ditemukan: {$this->sourceDirectory}");
        }

        $outputPath = trim($outputPath);

        if ($outputPath === '') {
            throw new RuntimeException('Path database GeoIP tujuan tidak boleh kosong.');
        }

        $binaryOutputPath = trim($binaryOutputPath ?? '');

        if ($binaryOutputPath === '') {
            $binaryOutputPath = preg_replace('/\.csv$/i', '.bin', $outputPath);

            if (! is_string($binaryOutputPath) || $binaryOutputPath === $outputPath) {
                $binaryOutputPath = $outputPath.'.bin';
            }
        }

        $locationsPath = $this->sourceFile($sourceDirectory, 'GeoLite2-Country-Locations-en.csv');
        $ipv4Path = $this->sourceFile($sourceDirectory, 'GeoLite2-Country-Blocks-IPv4.csv');
        $ipv6Path = $this->sourceFile($sourceDirectory, 'GeoLite2-Country-Blocks-IPv6.csv');

        foreach ([$locationsPath, $ipv4Path, $ipv6Path] as $path) {
            if (! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException("File GeoLite2 tidak ditemukan atau tidak dapat dibaca: {$path}");
            }
        }

        $this->locations = $this->loadLocations($locationsPath);

        if ($this->locations === []) {
            throw new RuntimeException('File Locations tidak berisi pemetaan negara yang valid.');
        }

        $this->countries = [];
        $this->countryIds = [];
        $this->skipped = 0;

        $outputDirectory = dirname($outputPath);

        if (! is_dir($outputDirectory) && ! @mkdir($outputDirectory, 0777, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException("Direktori output GeoIP tidak dapat dibuat: {$outputDirectory}");
        }

        $temporaryDirectory = $outputDirectory.DIRECTORY_SEPARATOR.'.geoip-import-'.bin2hex(random_bytes(8));

        if (! @mkdir($temporaryDirectory, 0777, true) && ! is_dir($temporaryDirectory)) {
            throw new RuntimeException("Direktori sementara GeoIP tidak dapat dibuat: {$temporaryDirectory}");
        }

        $temporaryOutput = $outputPath.'.tmp-'.bin2hex(random_bytes(4));
        $binaryDirectory = dirname($binaryOutputPath);

        if (! is_dir($binaryDirectory)
            && ! @mkdir($binaryDirectory, 0777, true)
            && ! is_dir($binaryDirectory)) {
            throw new RuntimeException("Direktori binary GeoIP tidak dapat dibuat: {$binaryDirectory}");
        }

        $labelsOutputPath = $binaryOutputPath.'.labels';

        $temporaryBinary = $binaryOutputPath.'.tmp-'.bin2hex(random_bytes(4));
        $temporaryLabels = $labelsOutputPath.'.tmp-'.bin2hex(random_bytes(4));
        $sortedFiles = [];

        try {
            $ipv4Records = $temporaryDirectory.DIRECTORY_SEPARATOR.'ipv4.bin';
            $ipv6Records = $temporaryDirectory.DIRECTORY_SEPARATOR.'ipv6.bin';

            $ipv4Count = $this->importBlocks($ipv4Path, 4, $ipv4Records);
            $ipv6Count = $this->importBlocks($ipv6Path, 6, $ipv6Records);

            if ($ipv4Count > 0) {
                $sortedIpv4 = $temporaryDirectory.DIRECTORY_SEPARATOR.'ipv4-sorted.bin';
                $this->sortRecordFile($ipv4Records, 4, $sortedIpv4);
                $sortedFiles[] = ['path' => $sortedIpv4, 'address_size' => 4];
            }

            if ($ipv6Count > 0) {
                $sortedIpv6 = $temporaryDirectory.DIRECTORY_SEPARATOR.'ipv6-sorted.bin';
                $this->sortRecordFile($ipv6Records, 16, $sortedIpv6);
                $sortedFiles[] = ['path' => $sortedIpv6, 'address_size' => 16];
            }

            $written = $this->writeDatabase($temporaryOutput, $sortedFiles);

            if ($written === 0) {
                throw new RuntimeException('Tidak ada rentang IP valid yang dapat diimpor dari file GeoLite2.');
            }

            $this->writeBinaryDatabase(
                $temporaryBinary,
                $temporaryLabels,
                $sortedFiles
            );

            // Labels dipasang lebih dahulu, lalu binary sebagai database utama.
            $this->replaceFile($temporaryLabels, $labelsOutputPath);
            $this->replaceFile($temporaryBinary, $binaryOutputPath);
            $this->replaceFile($temporaryOutput, $outputPath);

            return [
                'ipv4' => $ipv4Count,
                'ipv6' => $ipv6Count,
                'countries' => count($this->countries),
                'skipped' => $this->skipped,
            ];
        } finally {
            if (is_file($temporaryOutput)) {
                @unlink($temporaryOutput);
            }
            if (is_file($temporaryBinary)) {
                @unlink($temporaryBinary);
            }

            if (is_file($temporaryLabels)) {
                @unlink($temporaryLabels);
            }

            $this->deleteDirectory($temporaryDirectory);
        }
    }

    private function sourceFile(string $directory, string $filename): string
    {
        return $directory.DIRECTORY_SEPARATOR.$filename;
    }

    /**
     * @return array<string, array{code:string, name:string}>
     */
    private function loadLocations(string $path): array
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return [];
        }

        $locations = [];

        try {
            $firstRow = true;

            while (($row = fgetcsv($handle)) !== false) {
                if (! is_array($row) || count($row) < 6) {
                    $firstRow = false;

                    continue;
                }

                $geonameId = trim((string) $row[0]);

                if ($firstRow) {
                    $geonameId = ltrim($geonameId, "\xEF\xBB\xBF");
                    $firstRow = false;
                }

                if ($geonameId === '' || ! ctype_digit($geonameId)) {
                    continue;
                }

                $code = strtoupper(trim((string) $row[4]));
                $name = trim((string) $row[5]);

                if ($code === '') {
                    continue;
                }

                if ($name === '') {
                    $name = $code;
                }

                $locations[$geonameId] = [
                    'code' => $code,
                    'name' => $name,
                ];
            }
        } finally {
            fclose($handle);
        }

        return $locations;
    }

    private function importBlocks(string $path, int $family, string $recordPath): int
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("File Blocks tidak dapat dibaca: {$path}");
        }

        $recordHandle = @fopen($recordPath, 'wb');

        if ($recordHandle === false) {
            fclose($handle);

            throw new RuntimeException("File sementara GeoIP tidak dapat dibuat: {$recordPath}");
        }

        $addressSize = $family === 4 ? 4 : 16;
        $count = 0;

        try {
            $firstRow = true;

            while (($row = fgetcsv($handle)) !== false) {
                if (! is_array($row) || $row === [null] || count($row) < 1) {
                    $firstRow = false;

                    continue;
                }

                $network = trim((string) $row[0]);

                if ($firstRow) {
                    $network = ltrim($network, "\xEF\xBB\xBF");
                    $firstRow = false;
                }

                if ($network === '' || strcasecmp($network, 'network') === 0) {
                    continue;
                }

                $range = $this->cidrToRange($network, $family);

                if ($range === null) {
                    $this->skipped++;

                    continue;
                }

                $country = $this->countryFor($row);

                if ($country === null) {
                    $this->skipped++;

                    continue;
                }

                $countryKey = $country['code']."\0".$country['name'];

                if (isset($this->countryIds[$countryKey])) {
                    $countryId = $this->countryIds[$countryKey];
                } else {
                    $countryId = count($this->countries);
                    $this->countries[] = $country;
                    $this->countryIds[$countryKey] = $countryId;
                }

                $record = $range[0].$range[1].pack('N', $countryId);

                if (strlen($record) !== ($addressSize * 2) + 4) {
                    $this->skipped++;

                    continue;
                }

                if (fwrite($recordHandle, $record) === false) {
                    throw new RuntimeException("Gagal menulis file sementara GeoIP: {$recordPath}");
                }

                $count++;
            }
        } finally {
            fclose($handle);
            fclose($recordHandle);
        }

        return $count;
    }

    /**
     * @param  array<int, string|null>  $row
     * @return array{code:string, name:string}|null
     */
    private function countryFor(array $row): ?array
    {
        $geonameId = trim((string) ($row[1] ?? ''));

        if ($geonameId !== '' && isset($this->locations[$geonameId])) {
            return $this->locations[$geonameId];
        }

        $registeredGeonameId = trim((string) ($row[2] ?? ''));

        if ($registeredGeonameId !== '' && isset($this->locations[$registeredGeonameId])) {
            return $this->locations[$registeredGeonameId];
        }

        return null;
    }

    /**
     * @return array{0:string, 1:string}|null
     */
    private function cidrToRange(string $cidr, int $family): ?array
    {
        $parts = explode('/', $cidr, 2);
        $address = trim($parts[0]);

        if ($address === '') {
            return null;
        }

        $packed = @inet_pton($address);

        if ($packed === false) {
            return null;
        }

        $actualFamily = strlen($packed) === 4 ? 4 : 6;

        if ($actualFamily !== $family) {
            return null;
        }

        $maxBits = $family === 4 ? 32 : 128;

        if (count($parts) === 2) {
            $prefix = trim($parts[1]);

            if ($prefix === '' || ! ctype_digit($prefix)) {
                return null;
            }

            $prefix = (int) $prefix;
        } else {
            $prefix = $maxBits;
        }

        if ($prefix < 0 || $prefix > $maxBits) {
            return null;
        }

        $start = $this->applyPrefixMask($packed, $prefix);
        $end = $this->applyHostMask($start, $prefix);

        return [$start, $end];
    }

    private function applyPrefixMask(string $address, int $prefix): string
    {
        $length = strlen($address);
        $remaining = $prefix;
        $masked = '';

        for ($index = 0; $index < $length; $index++) {
            if ($remaining >= 8) {
                $masked .= $address[$index];
                $remaining -= 8;
            } elseif ($remaining > 0) {
                $mask = (0xFF << (8 - $remaining)) & 0xFF;
                $masked .= chr(ord($address[$index]) & $mask);
                $remaining = 0;
            } else {
                $masked .= "\x00";
            }
        }

        return $masked;
    }

    private function applyHostMask(string $address, int $prefix): string
    {
        $length = strlen($address);
        $remaining = $prefix;
        $broadcast = '';

        for ($index = 0; $index < $length; $index++) {
            if ($remaining >= 8) {
                $broadcast .= $address[$index];
                $remaining -= 8;
            } elseif ($remaining > 0) {
                $mask = (0xFF >> $remaining) & 0xFF;
                $broadcast .= chr(ord($address[$index]) | $mask);
                $remaining = 0;
            } else {
                $broadcast .= "\xFF";
            }
        }

        return $broadcast;
    }

    private function sortRecordFile(string $inputPath, int $addressSize, string $outputPath): void
    {
        $recordSize = ($addressSize * 2) + 4;
        $handle = @fopen($inputPath, 'rb');

        if ($handle === false) {
            throw new RuntimeException("File sementara GeoIP tidak dapat dibaca: {$inputPath}");
        }

        $chunkFiles = [];
        $chunkIndex = 0;

        try {
            while (! feof($handle)) {
                $data = $this->readBytes($handle, self::CHUNK_RECORDS * $recordSize);

                if ($data === '') {
                    break;
                }

                $records = str_split($data, $recordSize);

                if ($records !== [] && strlen($records[count($records) - 1]) !== $recordSize) {
                    array_pop($records);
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

                $chunkPath = $outputPath.'.chunk-'.$chunkIndex;
                $chunkHandle = @fopen($chunkPath, 'wb');

                if ($chunkHandle === false) {
                    throw new RuntimeException("File chunk GeoIP tidak dapat dibuat: {$chunkPath}");
                }

                try {
                    foreach ($records as $record) {
                        if (fwrite($chunkHandle, $record) === false) {
                            throw new RuntimeException("Gagal menulis chunk GeoIP: {$chunkPath}");
                        }
                    }
                } finally {
                    fclose($chunkHandle);
                }

                $chunkFiles[] = $chunkPath;
                $chunkIndex++;
            }
        } finally {
            fclose($handle);
        }

        if ($chunkFiles === []) {
            file_put_contents($outputPath, '');

            return;
        }

        if (count($chunkFiles) === 1) {
            if (! @rename($chunkFiles[0], $outputPath)) {
                if (! @copy($chunkFiles[0], $outputPath)) {
                    throw new RuntimeException("File GeoIP hasil sorting tidak dapat dibuat: {$outputPath}");
                }

                @unlink($chunkFiles[0]);
            }

            return;
        }

        $this->mergeChunkFiles($chunkFiles, $outputPath, $recordSize, $addressSize);
    }

    /**
     * @param  list<string>  $chunkFiles
     */
    private function mergeChunkFiles(array $chunkFiles, string $outputPath, int $recordSize, int $addressSize): void
    {
        $outputHandle = @fopen($outputPath, 'wb');

        if ($outputHandle === false) {
            throw new RuntimeException("File GeoIP hasil sorting tidak dapat dibuat: {$outputPath}");
        }

        $handles = [];

        // SplPriorityQueue is a max-heap. Invert the start/end bytes so the
        // smallest address is extracted first, then store [chunk, record] as
        // the payload so the next record can be read from the same chunk.
        $heap = new \SplPriorityQueue;
        $heap->setExtractFlags(\SplPriorityQueue::EXTR_DATA);

        try {
            foreach ($chunkFiles as $index => $chunkPath) {
                $handle = @fopen($chunkPath, 'rb');

                if ($handle === false) {
                    throw new RuntimeException("File chunk GeoIP tidak dapat dibaca: {$chunkPath}");
                }

                $handles[$index] = $handle;
                $record = $this->readBytes($handle, $recordSize);

                if ($record !== '') {
                    $heap->insert([$index, $record], $this->sortPriority($record, $addressSize));
                }
            }

            while (! $heap->isEmpty()) {
                $item = $heap->extract();

                if (! is_array($item) || count($item) !== 2) {
                    continue;
                }

                [$index, $record] = $item;

                if (fwrite($outputHandle, $record) === false) {
                    throw new RuntimeException("Gagal menulis file GeoIP hasil sorting: {$outputPath}");
                }

                $next = $this->readBytes($handles[$index], $recordSize);

                if ($next !== '') {
                    $heap->insert([$index, $next], $this->sortPriority($next, $addressSize));
                }
            }
        } finally {
            fclose($outputHandle);

            foreach ($handles as $handle) {
                fclose($handle);
            }

            foreach ($chunkFiles as $chunkPath) {
                @unlink($chunkPath);
            }
        }
    }

    /**
     * @param  list<array{path:string, address_size:int}>  $sortedFiles
     */
    private function writeDatabase(string $outputPath, array $sortedFiles): int
    {
        $outputHandle = @fopen($outputPath, 'wb');

        if ($outputHandle === false) {
            throw new RuntimeException("Database GeoIP tidak dapat dibuat: {$outputPath}");
        }

        $written = 0;

        try {
            fputcsv($outputHandle, ['start_ip', 'end_ip', 'country_code', 'country_name']);

            foreach ($sortedFiles as $file) {
                $addressSize = $file['address_size'];
                $recordSize = ($addressSize * 2) + 4;
                $handle = @fopen($file['path'], 'rb');

                if ($handle === false) {
                    throw new RuntimeException("File GeoIP hasil sorting tidak dapat dibaca: {$file['path']}");
                }

                try {
                    while (($record = $this->readBytes($handle, $recordSize)) !== '') {
                        if (strlen($record) !== $recordSize) {
                            break;
                        }

                        $startIp = @inet_ntop(substr($record, 0, $addressSize));
                        $endIp = @inet_ntop(substr($record, $addressSize, $addressSize));
                        $unpacked = unpack('Ncountry_id', substr($record, $addressSize * 2, 4));
                        $countryId = $unpacked['country_id'] ?? null;

                        if ($startIp === false || $endIp === false || $countryId === null) {
                            continue;
                        }

                        $country = $this->countries[$countryId] ?? null;

                        if ($country === null) {
                            continue;
                        }

                        fputcsv($outputHandle, [$startIp, $endIp, $country['code'], $country['name']]);
                        $written++;
                    }
                } finally {
                    fclose($handle);
                }
            }
        } finally {
            fclose($outputHandle);
        }

        return $written;
    }


    /**
     * Menulis database binary dengan header 16 byte:
     * - 8 byte magic EAZYIP01
     * - 4 byte jumlah record IPv4
     * - 4 byte jumlah record IPv6
     *
     * Record IPv4 = 12 byte.
     * Record IPv6 = 36 byte.
     *
     * @param list<array{path:string, address_size:int}> $sortedFiles
     */
    private function writeBinaryDatabase(
        string $binaryPath,
        string $labelsPath,
        array $sortedFiles
    ): void {
        $counts = [
            4 => 0,
            16 => 0,
        ];

        foreach ($sortedFiles as $file) {
            $recordSize = ($file['address_size'] * 2) + 4;
            $fileSize = @filesize($file['path']);

            if (! is_int($fileSize) || $fileSize % $recordSize !== 0) {
                throw new RuntimeException(
                    "Ukuran file hasil sorting GeoIP tidak valid: {$file['path']}"
                );
            }

            $counts[$file['address_size']] = intdiv($fileSize, $recordSize);
        }

        $labels = array_map(
            static fn (array $country): string => $country['name'],
            $this->countries
        );

        $json = json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if (@file_put_contents($labelsPath, $json) === false) {
            throw new RuntimeException("File labels GeoIP tidak dapat dibuat: {$labelsPath}");
        }

        $output = @fopen($binaryPath, 'wb');

        if ($output === false) {
            throw new RuntimeException("Database binary GeoIP tidak dapat dibuat: {$binaryPath}");
        }

        try {
            $header = 'EAZYIP01'.pack('N2', $counts[4], $counts[16]);

            if (fwrite($output, $header) !== strlen($header)) {
                throw new RuntimeException('Gagal menulis header database binary GeoIP.');
            }

            foreach ([4, 16] as $addressSize) {
                foreach ($sortedFiles as $file) {
                    if ($file['address_size'] !== $addressSize) {
                        continue;
                    }

                    $input = @fopen($file['path'], 'rb');

                    if ($input === false) {
                        throw new RuntimeException(
                            "File hasil sorting GeoIP tidak dapat dibaca: {$file['path']}"
                        );
                    }

                    try {
                        $copied = stream_copy_to_stream($input, $output);

                        if ($copied === false) {
                            throw new RuntimeException(
                                "Gagal menyalin record GeoIP: {$file['path']}"
                            );
                        }
                    } finally {
                        fclose($input);
                    }
                }
            }

            if (! fflush($output)) {
                throw new RuntimeException('Gagal menyelesaikan penulisan database binary GeoIP.');
            }
        } finally {
            fclose($output);
        }
    }

    private function sortPriority(string $record, int $addressSize): string
    {
        return ~substr($record, 0, $addressSize)
            .~substr($record, $addressSize, $addressSize);
    }

    private function replaceFile(string $temporaryPath, string $destinationPath): void
    {
        if (@rename($temporaryPath, $destinationPath)) {
            return;
        }

        if (is_file($destinationPath)) {
            @unlink($destinationPath);
        }

        if (! @rename($temporaryPath, $destinationPath)) {
            throw new RuntimeException("Database GeoIP tidak dapat dipindahkan ke: {$destinationPath}");
        }
    }

    private function readBytes($handle, int $length): string
    {
        if ($length <= 0) {
            return '';
        }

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

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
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
}
