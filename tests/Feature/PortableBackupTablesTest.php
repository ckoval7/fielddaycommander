<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Services\PortableBackupFormat;
use Illuminate\Support\Facades\DB;

/*
 * If this fails after adding a migration, decide whether a portable backup
 * carries the new table, and add it to CARRIED_TABLES or SKIPPED_TABLES in
 * App\Services\PortableBackupFormat. Carry anything a club would miss after
 * moving servers; skip only what the app rebuilds or what can't work on
 * another server.
 */
test('every table is either carried or skipped by portable backups', function () {
    $tables = PortableBackupFormat::tables(DB::connection());
    $listed = [...PortableBackupFormat::CARRIED_TABLES, ...PortableBackupFormat::SKIPPED_TABLES];
    sort($listed);

    expect(array_values(array_diff($tables, $listed)))->toBe([], 'These tables need a place in CARRIED_TABLES or SKIPPED_TABLES')
        ->and(array_values(array_diff($listed, $tables)))->toBe([], 'These listed tables no longer exist')
        ->and(array_intersect(PortableBackupFormat::CARRIED_TABLES, PortableBackupFormat::SKIPPED_TABLES))->toBe([]);
});

test('carried tables are every table but the skipped ones', function () {
    expect(PortableBackupFormat::carriedTables(DB::connection()))->toBe(PortableBackupFormat::CARRIED_TABLES);
});
