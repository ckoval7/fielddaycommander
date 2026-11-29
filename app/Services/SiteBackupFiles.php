<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use App\Support\ZipStreamWriter;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The uploaded files side of whole-site backups (storage/app/private and
 * public), and the checkout.json kept from a hosting check-out file.
 */
class SiteBackupFiles
{
    /**
     * Folders under storage/app that hold uploaded files.
     *
     * @var list<string>
     */
    private const array FILE_ROOTS = ['private', 'public'];

    /**
     * Paths under storage/app that are never backed up or replaced:
     * album downloads, which are temporary, and the kept checkout.json.
     *
     * @var list<string>
     */
    private const array SKIPPED_PATHS = ['private/exports', SiteBackupService::KEPT_CHECKOUT];

    /**
     * Already-compressed files are stored as they are, which saves time on
     * small hardware and loses nothing.
     *
     * @var list<string>
     */
    private const array STORED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'zip', 'gz', 'mp4', 'mov', 'pdf'];

    /**
     * The strings checkout.json must hold.
     *
     * @var list<string>
     */
    private const array CHECKOUT_FIELDS = ['club', 'checkout_id', 'token', 'hosted_url'];

    /**
     * @param  string  $filesRoot  The folder holding private/ and public/
     */
    public function __construct(private readonly string $filesRoot) {}

    public function addTo(ZipStreamWriter $zip): void
    {
        foreach ($this->backedUpFiles() as $relative => $absolute) {
            $compress = ! in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), self::STORED_EXTENSIONS, true);
            $zip->addFile(SiteBackupService::FILES_PREFIX.$relative, $absolute, $compress);
        }
    }

    /**
     * Every uploaded file, keyed by its path under storage/app with forward slashes.
     *
     * @return array<string, string>
     */
    private function backedUpFiles(): array
    {
        $files = [];

        foreach (self::FILE_ROOTS as $root) {
            $directory = "{$this->filesRoot}/{$root}";

            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $relative = $root.'/'.str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));

                if (! $this->isSkipped($relative)) {
                    $files[$relative] = $file->getPathname();
                }
            }
        }

        return $files;
    }

    private function isSkipped(string $relative): bool
    {
        foreach (self::SKIPPED_PATHS as $skipped) {
            if ($relative === $skipped || str_starts_with($relative, "{$skipped}/")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Swap this server's uploaded files for the backup's, keeping the
     * paths that are never backed up.
     */
    public function replace(string $extracted): void
    {
        foreach (self::FILE_ROOTS as $root) {
            $target = "{$this->filesRoot}/{$root}";
            File::ensureDirectoryExists($target);

            foreach (File::files($target, true) as $file) {
                if (! $this->isSkipped($root.'/'.$file->getFilename())) {
                    File::delete($file->getPathname());
                }
            }

            foreach (File::directories($target) as $directory) {
                if (! $this->isSkipped($root.'/'.basename($directory))) {
                    File::deleteDirectory($directory);
                }
            }

            if (is_dir("{$extracted}/{$root}")) {
                File::copyDirectory("{$extracted}/{$root}", $target);
            }
        }
    }

    /**
     * Whether a files/ entry in a backup is safe to unpack: under one of the
     * upload folders, with no way to climb out of it, and not a skipped path.
     */
    public function isAllowedPath(string $name): bool
    {
        if (! str_starts_with($name, SiteBackupService::FILES_PREFIX) || str_contains($name, '\\') || str_contains($name, ':')) {
            return false;
        }

        $segments = explode('/', substr($name, strlen(SiteBackupService::FILES_PREFIX)));

        return in_array($segments[0], self::FILE_ROOTS, true)
            && count($segments) > 1
            && ! in_array('..', $segments, true)
            && ! in_array('', $segments, true)
            && ! $this->isSkipped(implode('/', $segments));
    }

    /**
     * The checkout.json kept from the hosting check-out file this server was
     * restored from, exactly as it came, or null if there isn't one.
     */
    public function keptCheckout(): ?string
    {
        $path = $this->keptCheckoutPath();

        return File::isFile($path) ? File::get($path) : null;
    }

    /**
     * Keep a check-out file's checkout.json for the check-in file, or remove
     * a kept one when any other backup is restored.
     */
    public function keep(?string $checkout): void
    {
        $path = $this->keptCheckoutPath();

        if ($checkout === null) {
            File::delete($path);

            return;
        }

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $checkout);
    }

    /**
     * The backup's checkout.json, checked, or null if it has none.
     *
     * @throws SiteBackupException
     */
    public function readCheckout(string $work): ?string
    {
        $path = $work.'/'.SiteBackupService::CHECKOUT_ENTRY;

        if (! File::isFile($path)) {
            return null;
        }

        $contents = File::get($path);
        $checkout = json_decode($contents, true);

        foreach (self::CHECKOUT_FIELDS as $field) {
            if (! is_array($checkout) || ! is_string($checkout[$field] ?? null) || $checkout[$field] === '') {
                throw new SiteBackupException('The hosting check-out details in this backup are damaged. Nothing was restored or changed.', SiteBackupError::NotABackup);
            }
        }

        return $contents;
    }

    private function keptCheckoutPath(): string
    {
        return $this->filesRoot.'/'.SiteBackupService::KEPT_CHECKOUT;
    }
}
