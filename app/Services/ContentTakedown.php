<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Exceptions\ContentTakedownException;
use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\Image;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use ZipArchive;

/**
 * Removes one uploaded file for good when hosting staff take it down: the
 * file and its thumbnail, its record, any copy still waiting in Livewire's
 * temporary uploads, and this install's own backups that hold it. Used by
 * the content:take-down command, which the hosting control plane runs.
 *
 * Kinds: "image" (a gallery photo, by id, soft-deleted ones included),
 * "equipment-photo" (by equipment id) and "site-logo" (no id).
 */
class ContentTakedown
{
    /** @var list<string> */
    public const array KINDS = ['image', 'equipment-photo', 'site-logo'];

    /** The backup ZIP folder each storage disk's files sit under. */
    private const array BACKUP_ROOTS = ['local' => 'private', 'public' => 'public'];

    /**
     * Find the item, or null when it doesn't exist or has nothing stored.
     *
     * @return array{kind: string, id: int|null, disk: string, path: string, files: list<string>, filename: string|null, mime_type: string|null, bytes: int|null, upload_sha256: string|null, uploaded_at: string|null, deleted_at: string|null, event: array{id: int, name: string|null}|null, uploader: array{id: int, name: string, call_sign: string|null, email: string|null}|null}|null
     */
    public function find(string $kind, ?int $id): ?array
    {
        return match ($kind) {
            'image' => $this->findImage($id),
            'equipment-photo' => $this->findEquipmentPhoto($id),
            'site-logo' => $this->findSiteLogo(),
            default => throw new InvalidArgumentException("Unknown kind {$kind}."),
        };
    }

    /**
     * Write the stored file's bytes to the stream.
     *
     * @param  array{disk: string, path: string}  $item
     * @param  resource  $out
     */
    public function stream(array $item, $out): int
    {
        $in = Storage::disk($item['disk'])->readStream($item['path']);

        if (! is_resource($in)) {
            throw new ContentTakedownException('The file could not be read.');
        }

        try {
            $bytes = stream_copy_to_stream($in, $out);
        } finally {
            fclose($in);
        }

        if ($bytes === false) {
            throw new ContentTakedownException('The file could not be sent.');
        }

        return $bytes;
    }

    /**
     * Remove the item everywhere this install keeps it.
     *
     * @param  array{kind: string, id: int|null, disk: string, path: string, files: list<string>, upload_sha256: string|null}  $item
     * @return array{files: int, temporary_uploads: int, backups: int}
     */
    public function remove(array $item): array
    {
        $disk = Storage::disk($item['disk']);
        $hashes = array_values(array_filter([
            $item['upload_sha256'],
            $disk->exists($item['path']) ? hash_file('sha256', $disk->path($item['path'])) : null,
        ]));

        $backups = $this->removeBackupsHolding($item);

        $files = 0;
        foreach ($item['files'] as $path) {
            if ($disk->exists($path) && $disk->delete($path)) {
                $files++;
            }
        }

        match ($item['kind']) {
            'image' => Image::withTrashed()->whereKey($item['id'])->forceDelete(),
            'equipment-photo' => Equipment::withTrashed()->whereKey($item['id'])->update(['photo_path' => null]),
            'site-logo' => Setting::set('site_logo_path', ''),
        };

        $temporaryUploads = $this->removeTemporaryUploads($hashes);

        AuditLog::log('content.taken_down', userId: User::query()->where('call_sign', User::SYSTEM_CALL_SIGN)->value('id'), newValues: [
            'kind' => $item['kind'],
            'id' => $item['id'],
        ], isCritical: true, ipAddress: '127.0.0.1');

        return ['files' => $files, 'temporary_uploads' => $temporaryUploads, 'backups' => $backups];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findImage(?int $id): ?array
    {
        $image = $id === null ? null : Image::withTrashed()->with(['uploader', 'eventConfiguration.event'])->find($id);

        if ($image === null) {
            return null;
        }

        $info = pathinfo($image->storage_path);
        $thumbnail = $info['dirname'].'/'.$info['filename'].'_thumb.jpg';

        return $this->describe('image', $image->id, 'local', $image->storage_path, [$image->storage_path, $thumbnail], [
            'filename' => $image->filename,
            'mime_type' => $image->mime_type,
            'upload_sha256' => $image->file_hash,
            'uploaded_at' => $image->created_at?->toIso8601String(),
            'deleted_at' => $image->deleted_at?->toIso8601String(),
            'event' => $image->eventConfiguration ? [
                'id' => $image->eventConfiguration->id,
                'name' => $image->eventConfiguration->event?->name,
            ] : null,
            'uploader' => $this->person($image->uploader),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEquipmentPhoto(?int $id): ?array
    {
        $equipment = $id === null ? null : Equipment::withTrashed()->with('owner')->find($id);

        if ($equipment === null || blank($equipment->photo_path)) {
            return null;
        }

        return $this->describe('equipment-photo', $equipment->id, 'public', $equipment->photo_path, [$equipment->photo_path], [
            'uploaded_at' => $equipment->updated_at?->toIso8601String(),
            'deleted_at' => $equipment->deleted_at?->toIso8601String(),
            'uploader' => $this->person($equipment->owner),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSiteLogo(): ?array
    {
        $path = Setting::get('site_logo_path');

        if (blank($path)) {
            return null;
        }

        return $this->describe('site-logo', null, 'public', $path, [$path], []);
    }

    /**
     * @param  list<string>  $files
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function describe(string $kind, ?int $id, string $disk, string $path, array $files, array $details): array
    {
        $storage = Storage::disk($disk);
        $exists = $storage->exists($path);

        return [
            'kind' => $kind,
            'id' => $id,
            'disk' => $disk,
            'path' => $path,
            'files' => $files,
            'exists' => $exists,
            'filename' => $details['filename'] ?? basename($path),
            'mime_type' => $details['mime_type'] ?? ($exists ? $storage->mimeType($path) : null),
            'bytes' => $exists ? $storage->size($path) : null,
            'upload_sha256' => $details['upload_sha256'] ?? null,
            'uploaded_at' => $details['uploaded_at'] ?? null,
            'deleted_at' => $details['deleted_at'] ?? null,
            'event' => $details['event'] ?? null,
            'uploader' => $details['uploader'] ?? null,
        ];
    }

    /**
     * @return array{id: int, name: string, call_sign: string|null, email: string|null}|null
     */
    private function person(?User $user): ?array
    {
        return $user === null ? null : [
            'id' => $user->id,
            'name' => trim($user->first_name.' '.$user->last_name),
            'call_sign' => $user->call_sign,
            'email' => $user->email,
        ];
    }

    /**
     * Delete this install's own backups that hold any of the item's files.
     *
     * @param  array{disk: string, files: list<string>}  $item
     */
    private function removeBackupsHolding(array $item): int
    {
        $directory = rtrim((string) config('backup.path'), '/\\');

        if (! File::isDirectory($directory)) {
            return 0;
        }

        $entries = array_map(
            fn (string $path): string => SiteBackupService::FILES_PREFIX.self::BACKUP_ROOTS[$item['disk']].'/'.ltrim($path, '/'),
            $item['files'],
        );

        $removed = 0;
        foreach (File::files($directory) as $file) {
            if (strtolower($file->getExtension()) !== 'zip') {
                continue;
            }

            if ($this->zipHoldsAny($file->getPathname(), $entries) && File::delete($file->getPathname())) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * @param  list<string>  $entries
     */
    private function zipHoldsAny(string $path, array $entries): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            foreach ($entries as $entry) {
                if ($zip->locateName($entry) !== false) {
                    return true;
                }
            }

            return false;
        } finally {
            $zip->close();
        }
    }

    /**
     * Delete uploads still waiting in Livewire's temporary folder whose bytes
     * match the item, as uploaded or as stored.
     *
     * @param  list<string>  $hashes
     */
    private function removeTemporaryUploads(array $hashes): int
    {
        if ($hashes === []) {
            return 0;
        }

        /** @var Filesystem $storage */
        $storage = FileUploadConfiguration::storage();
        $removed = 0;

        foreach ($storage->files(FileUploadConfiguration::directory()) as $path) {
            $stream = $storage->readStream($path);

            if (! is_resource($stream)) {
                continue;
            }

            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            fclose($stream);

            if (in_array(hash_final($context), $hashes, true) && $storage->delete($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
