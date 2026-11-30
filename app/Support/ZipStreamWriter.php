<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

use App\Exceptions\ZipStreamException;
use DeflateContext;
use HashContext;

/**
 * Writes a ZIP file front to back to any writable stream, including one
 * that can't seek, like stdout. Nothing is staged on disk: each entry's
 * sizes and CRC go in a data descriptor after its data, and the central
 * directory comes last.
 *
 * Every entry uses ZIP64 sizes and offsets, so archives and entries over
 * 4 GB work, and names are marked UTF-8. libzip (PHP's ZipArchive), Info-ZIP
 * unzip, Python's zipfile, 7-Zip and Windows Explorer all read the result.
 */
final class ZipStreamWriter implements EntrySink
{
    private const int BUFFER_BYTES = 65536;

    private const int READ_BYTES = 1048576;

    /** Bit 3: sizes in a data descriptor. Bit 11: UTF-8 names. */
    private const int FLAGS = 0x0808;

    private const int VERSION = 45;

    private const int MAX_32 = 0xFFFFFFFF;

    private int $offset = 0;

    private string $buffer = '';

    /**
     * @var list<array{name: string, method: int, crc: int, compressed: int, size: int, offset: int}>
     */
    private array $entries = [];

    /**
     * @var array{name: string, method: int, offset: int, size: int, compressed: int, crc: HashContext, deflate: DeflateContext|null}|null
     */
    private ?array $open = null;

    private readonly int $dosTime;

    private readonly int $dosDate;

    /**
     * @param  resource  $stream
     */
    public function __construct(private $stream)
    {
        $now = getdate();
        $this->dosTime = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
        $this->dosDate = ((max(1980, $now['year']) - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
    }

    /**
     * Start an entry, to be filled with write() and closed with endEntry().
     *
     * @param  bool  $compress  False to store as-is, for data that's already compressed
     */
    public function beginEntry(string $name, bool $compress = true): void
    {
        if ($this->open !== null) {
            throw new ZipStreamException("The ZIP entry {$this->open['name']} is still open.");
        }

        $method = $compress ? 8 : 0;
        $offset = $this->offset;

        // Sizes are unknown up front, so the ZIP64 extra field holds zeros
        // and the real sizes follow in the data descriptor.
        $extra = pack('vv', 0x0001, 16).str_repeat("\0", 16);

        $this->emit(pack('VvvvvvVVVvv', 0x04034B50, self::VERSION, self::FLAGS, $method, $this->dosTime, $this->dosDate, 0, self::MAX_32, self::MAX_32, strlen($name), strlen($extra)).$name.$extra);

        $this->open = [
            'name' => $name,
            'method' => $method,
            'offset' => $offset,
            'size' => 0,
            'compressed' => 0,
            'crc' => hash_init('crc32b'),
            'deflate' => $compress ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : null,
        ];
    }

    public function write(string $data): void
    {
        if ($this->open === null) {
            throw new ZipStreamException('No ZIP entry is open.');
        }

        if ($data === '') {
            return;
        }

        hash_update($this->open['crc'], $data);
        $this->open['size'] += strlen($data);

        $out = $this->open['deflate'] === null ? $data : deflate_add($this->open['deflate'], $data, ZLIB_NO_FLUSH);
        $this->open['compressed'] += strlen($out);
        $this->emit($out);
    }

    public function endEntry(): void
    {
        if ($this->open === null) {
            throw new ZipStreamException('No ZIP entry is open.');
        }

        if ($this->open['deflate'] !== null) {
            $out = deflate_add($this->open['deflate'], '', ZLIB_FINISH);
            $this->open['compressed'] += strlen($out);
            $this->emit($out);
        }

        $crc = (int) hexdec(hash_final($this->open['crc']));
        $this->emit(pack('VVPP', 0x08074B50, $crc, $this->open['compressed'], $this->open['size']));

        $this->entries[] = [
            'name' => $this->open['name'],
            'method' => $this->open['method'],
            'crc' => $crc,
            'compressed' => $this->open['compressed'],
            'size' => $this->open['size'],
            'offset' => $this->open['offset'],
        ];

        $this->open = null;
    }

    public function addString(string $name, string $contents, bool $compress = true): void
    {
        $this->beginEntry($name, $compress);
        $this->write($contents);
        $this->endEntry();
    }

    /**
     * Copy a file into the ZIP a chunk at a time.
     */
    public function addFile(string $name, string $path, bool $compress = true): void
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new ZipStreamException("{$path} could not be read.");
        }

        try {
            $this->beginEntry($name, $compress);

            while (! feof($handle)) {
                $chunk = fread($handle, self::READ_BYTES);

                if ($chunk === false) {
                    throw new ZipStreamException("{$path} could not be read.");
                }

                $this->write($chunk);
            }

            $this->endEntry();
        } finally {
            fclose($handle);
        }
    }

    /**
     * Write the central directory and flush. Returns the ZIP's size in bytes.
     */
    public function finish(): int
    {
        if ($this->open !== null) {
            throw new ZipStreamException("The ZIP entry {$this->open['name']} is still open.");
        }

        $start = $this->offset;

        foreach ($this->entries as $entry) {
            $extra = pack('vvPPP', 0x0001, 24, $entry['size'], $entry['compressed'], $entry['offset']);

            $this->emit(pack('VvvvvvvVVVvvvvvVV', 0x02014B50, (3 << 8) | self::VERSION, self::VERSION, self::FLAGS, $entry['method'], $this->dosTime, $this->dosDate, $entry['crc'], self::MAX_32, self::MAX_32, strlen($entry['name']), strlen($extra), 0, 0, 0, 0100644 << 16, self::MAX_32).$entry['name'].$extra);
        }

        $count = count($this->entries);
        $size = $this->offset - $start;
        $zip64End = $this->offset;

        $this->emit(pack('VPvvVVPPPP', 0x06064B50, 44, (3 << 8) | self::VERSION, self::VERSION, 0, 0, $count, $count, $size, $start));
        $this->emit(pack('VVPV', 0x07064B50, 0, $zip64End, 1));
        $this->emit(pack('VvvvvVVv', 0x06054B50, 0xFFFF, 0xFFFF, 0xFFFF, 0xFFFF, self::MAX_32, self::MAX_32, 0));

        $this->flush();

        return $this->offset;
    }

    private function emit(string $bytes): void
    {
        $this->buffer .= $bytes;
        $this->offset += strlen($bytes);

        if (strlen($this->buffer) >= self::BUFFER_BYTES) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        $length = strlen($this->buffer);
        $written = 0;

        while ($written < $length) {
            $result = fwrite($this->stream, substr($this->buffer, $written));

            if ($result === false || $result === 0) {
                throw new ZipStreamException('The backup could not be written. Check the free disk space, or whether the receiving end closed the connection.');
            }

            $written += $result;
        }

        $this->buffer = '';
    }
}
