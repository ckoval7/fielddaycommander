<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

use App\Exceptions\ZipStreamException;

/**
 * Writes entries as files under a folder, keeping their relative names.
 */
final class DirectorySink implements EntrySink
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly string $directory) {}

    public function beginEntry(string $name, bool $compress = true): void
    {
        $path = $this->directory.'/'.$name;

        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0775, true) && ! is_dir(dirname($path))) {
            throw new ZipStreamException("The folder for {$name} could not be created.");
        }

        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new ZipStreamException("{$name} could not be written. Check the free disk space.");
        }

        $this->handle = $handle;
    }

    public function write(string $data): void
    {
        if ($this->handle === null || fwrite($this->handle, $data) !== strlen($data)) {
            throw new ZipStreamException('A file could not be written. Check the free disk space.');
        }
    }

    public function endEntry(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
