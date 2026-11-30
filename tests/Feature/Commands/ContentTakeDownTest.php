<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\Image;
use App\Models\Setting;
use App\Models\User;
use App\Services\ContentTakedown;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    config(['backup.path' => $this->backupDir = sys_get_temp_dir().'/takedown-'.uniqid()]);
    File::ensureDirectoryExists($this->backupDir);
    config(['auth-security.audit_logging_enabled' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->backupDir);
});

/**
 * @return array{0: int, 1: array<string, mixed>}
 */
function takeDown(array $arguments): array
{
    $exit = Artisan::call('content:take-down', $arguments + ['--json' => true]);
    $lines = array_values(array_filter(explode("\n", trim(Artisan::output()))));

    return [$exit, json_decode((string) end($lines), true)];
}

function galleryPhoto(string $bytes = 'photo-bytes', array $attributes = []): Image
{
    $path = 'gallery/1/ab/'.fake()->uuid().'.jpg';
    Storage::disk('local')->put($path, $bytes);
    Storage::disk('local')->put(str_replace('.jpg', '_thumb.jpg', $path), 'thumb-bytes');

    return Image::factory()->create($attributes + ['storage_path' => $path, 'file_hash' => hash('sha256', 'as-uploaded')]);
}

function backupHolding(string $directory, string $name, array $entries): string
{
    $zip = new ZipArchive;
    $zip->open($path = "{$directory}/{$name}", ZipArchive::CREATE);
    $zip->addFromString('backup.json', '{}');
    foreach ($entries as $entry) {
        $zip->addFromString($entry, 'x');
    }
    $zip->close();

    return $path;
}

test('show describes a gallery photo and changes nothing', function () {
    $uploader = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Ryan', 'call_sign' => 'K1ABC']);
    $image = galleryPhoto(attributes: ['uploaded_by_user_id' => $uploader->id, 'filename' => 'field.jpg']);

    [$exit, $result] = takeDown(['kind' => 'image', 'id' => $image->id, '--show' => true]);

    expect($exit)->toBe(0)
        ->and($result['ok'])->toBeTrue()
        ->and($result['item'])->toMatchArray([
            'kind' => 'image',
            'id' => $image->id,
            'path' => $image->storage_path,
            'filename' => 'field.jpg',
            'bytes' => strlen('photo-bytes'),
            'upload_sha256' => hash('sha256', 'as-uploaded'),
        ])
        ->and($result['item']['uploader'])->toMatchArray(['name' => 'Pat Ryan', 'call_sign' => 'K1ABC']);

    Storage::disk('local')->assertExists($image->storage_path);
    expect(Image::find($image->id))->not->toBeNull();
});

test('show finds a photo someone already deleted in the app', function () {
    $image = galleryPhoto();
    $image->delete();

    [$exit, $result] = takeDown(['kind' => 'image', 'id' => $image->id, '--show' => true]);

    expect($exit)->toBe(0)->and($result['item']['deleted_at'])->not->toBeNull();
});

test('stream writes the stored bytes exactly', function () {
    $image = galleryPhoto("\x00\xffraw jpeg");
    $takedown = app(ContentTakedown::class);
    $out = fopen('php://memory', 'w+b');

    $bytes = $takedown->stream($takedown->find('image', $image->id), $out);

    rewind($out);
    expect($bytes)->toBe(10)->and(stream_get_contents($out))->toBe("\x00\xffraw jpeg");
});

test('remove deletes the photo, its thumbnail, its row, matching temporary uploads and backups holding it', function () {
    $image = galleryPhoto();
    $thumbnail = str_replace('.jpg', '_thumb.jpg', $image->storage_path);
    $temporary = FileUploadConfiguration::storage();
    $temporary->put('livewire-tmp/abc-meta.jpg', 'as-uploaded');
    $temporary->put('livewire-tmp/other.jpg', 'someone else');
    $holding = backupHolding($this->backupDir, 'Field Day Commander Manual 1.zip', ['files/private/'.$image->storage_path]);
    $holdingThumb = backupHolding($this->backupDir, 'Field Day Commander Manual 2.zip', ['files/private/'.$thumbnail]);
    $clean = backupHolding($this->backupDir, 'Field Day Commander Manual 3.zip', ['files/private/gallery/1/ab/other.jpg']);

    [$exit, $result] = takeDown(['kind' => 'image', 'id' => $image->id, '--remove' => true]);

    expect($exit)->toBe(0)
        ->and($result['removed'])->toBe(['files' => 2, 'temporary_uploads' => 1, 'backups' => 2]);

    Storage::disk('local')->assertMissing($image->storage_path);
    Storage::disk('local')->assertMissing($thumbnail);
    expect($temporary->exists('livewire-tmp/abc-meta.jpg'))->toBeFalse()
        ->and($temporary->exists('livewire-tmp/other.jpg'))->toBeTrue();
    expect(Image::withTrashed()->find($image->id))->toBeNull()
        ->and(File::exists($holding))->toBeFalse()
        ->and(File::exists($holdingThumb))->toBeFalse()
        ->and(File::exists($clean))->toBeTrue()
        ->and(AuditLog::where('action', 'content.taken_down')->exists())->toBeTrue();
});

test('remove is safe to repeat after the files are already gone', function () {
    $image = galleryPhoto();
    Storage::disk('local')->delete($image->storage_path);

    [$exit, $result] = takeDown(['kind' => 'image', 'id' => $image->id, '--remove' => true]);

    expect($exit)->toBe(0)->and(Image::withTrashed()->find($image->id))->toBeNull();

    [$exit, $result] = takeDown(['kind' => 'image', 'id' => $image->id, '--remove' => true]);

    expect($exit)->toBe(1)->and($result['code'])->toBe('not_found');
});

test('remove clears an equipment photo and keeps the equipment', function () {
    Storage::disk('public')->put('equipment-photos/rig.jpg', 'rig');
    $equipment = Equipment::factory()->create(['photo_path' => 'equipment-photos/rig.jpg']);

    [$exit] = takeDown(['kind' => 'equipment-photo', 'id' => $equipment->id, '--remove' => true]);

    expect($exit)->toBe(0)->and($equipment->fresh()->photo_path)->toBeNull();
    Storage::disk('public')->assertMissing('equipment-photos/rig.jpg');
});

test('remove clears the site logo', function () {
    Storage::disk('public')->put('branding/logo-1.png', 'logo');
    Setting::set('site_logo_path', 'branding/logo-1.png');

    [$exit] = takeDown(['kind' => 'site-logo', '--remove' => true]);

    expect($exit)->toBe(0)->and(Setting::get('site_logo_path'))->toBeEmpty();
    Storage::disk('public')->assertMissing('branding/logo-1.png');
});

test('it reports not_found and invalid with their codes', function () {
    [$exit, $result] = takeDown(['kind' => 'image', 'id' => 999, '--show' => true]);
    expect($exit)->toBe(1)->and($result['code'])->toBe('not_found');

    [$exit, $result] = takeDown(['kind' => 'image', 'id' => 1, '--show' => true, '--remove' => true]);
    expect($exit)->toBe(2)->and($result['code'])->toBe('invalid');

    [$exit, $result] = takeDown(['kind' => 'avatar', 'id' => 1, '--show' => true]);
    expect($result['code'])->toBe('invalid');
});
