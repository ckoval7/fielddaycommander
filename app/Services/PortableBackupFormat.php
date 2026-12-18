<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use JsonException;

/**
 * Format 2 ("portable") backups: the database as one JSON Lines file per
 * table, written through Laravel so a backup made on one database engine
 * loads on another (SQLite on the Windows server, MySQL on Docker and hosted).
 *
 * The zip holds:
 *
 *   backup.json         the manifest, with per-table row counts and sha256s
 *   settings.env        APP_KEY, APP_PREVIOUS_KEYS and (optionally) MAIL_*
 *   data/<table>.jsonl  one JSON object per row, in primary-key order
 *   files/private/..., files/public/...   uploaded files, as in format 1
 *   checkout.json       only in hosting check-out and check-in files
 *
 * Each line of a data file is a JSON object of column name to value, ending
 * in "\n". Values are encoded so they load the same on any engine:
 *
 * - NULL, integers, floats and text are plain JSON values. Booleans are 0/1.
 * - Decimal columns are JSON strings of the exact stored value ("14.074000"),
 *   so no precision is lost to floating point.
 * - Date and time columns are strings as Laravel stores them
 *   ("2026-06-28 14:05:00", "2026-06-28" for dates, fractions kept).
 *   A value stored with a "T" or a UTC offset is converted to the app's
 *   time zone in that form, and a date column holding a midnight datetime is
 *   written as the date, because MySQL refuses both in strict mode.
 * - Binary columns, and any text that isn't valid UTF-8, are an object
 *   {"$base64": "..."}. No other value is ever an object: JSON columns are
 *   written as the text they hold, so the marker can't be confused with data.
 *
 * Every table is either carried or skipped, and both lists are kept here so
 * a new table needs an explicit choice (PortableBackupTablesTest fails until
 * it gets one). A table in neither list is still carried, so a forgotten
 * table is never silently lost.
 */
final class PortableBackupFormat
{
    public const int FORMAT = 2;

    public const string DATA_PREFIX = 'data/';

    public const string DATA_EXTENSION = '.jsonl';

    public const string BINARY_MARKER = '$base64';

    /**
     * Rows read per query, and the most rows per insert.
     */
    public const int CHUNK = 500;

    /**
     * Tables that are never carried: queues, caches and sessions, which the
     * app rebuilds or which make no sense on another server, password reset
     * links, which are short-lived and point at the old server's address,
     * emails held for a digest, which go out within minutes, and the
     * migrations table, which the restore rebuilds as it migrates.
     *
     * @var list<string>
     */
    public const array SKIPPED_TABLES = [
        'cache',
        'cache_locks',
        // Demo mode's central database: visitor sessions, the pool of
        // throwaway databases, analytics and Relay routing. Never club data.
        'demo_events',
        'demo_participants',
        'demo_pool_databases',
        'demo_relay_routes',
        'demo_sessions',
        'failed_jobs',
        'job_batches',
        'jobs',
        'migrations',
        'password_reset_tokens',
        'pending_digest_mails',
        'sessions',
    ];

    /**
     * Tables that are carried. Tables seeded by migrations (bands, modes,
     * roles, permissions and so on) are carried too, because clubs can edit
     * them and contacts refer to them by id.
     *
     * @var list<string>
     */
    public const array CARRIED_TABLES = [
        'adif_import_records',
        'adif_imports',
        'audit_logs',
        'band_equipment',
        'bands',
        'bonus_types',
        'bulletin_schedule_entries',
        'contacts',
        'dashboards',
        'equipment',
        'equipment_event',
        'event_bonuses',
        'event_configurations',
        'event_interests',
        'event_types',
        'events',
        'external_logger_settings',
        'guestbook_entries',
        'images',
        'messages',
        'mode_rule_points',
        'model_has_permissions',
        'model_has_roles',
        'modes',
        'notifications',
        'operating_classes',
        'operating_sessions',
        'organizations',
        'permissions',
        'relays',
        'role_has_permissions',
        'roles',
        'safety_checklist_entries',
        'safety_checklist_items',
        'saved_locations',
        'sections',
        'shift_assignments',
        'shift_roles',
        'shifts',
        'station_devices',
        'stations',
        'system_config',
        'user_invitations',
        'users',
        'w1aw_bulletins',
        'world_radio_league_connections',
        'world_radio_league_contact_syncs',
        'world_radio_league_uploads',
    ];

    /**
     * @var list<string>
     */
    private const array DECIMAL_TYPES = ['decimal', 'numeric'];

    /**
     * @var list<string>
     */
    private const array DATETIME_TYPES = ['datetime', 'timestamp', 'timestamptz', 'datetime2', 'datetimeoffset'];

    /**
     * @var list<string>
     */
    private const array BINARY_TYPES = ['blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary', 'bytea', 'image'];

    /**
     * Every table in the connection's database, except the engine's own.
     *
     * @return list<string>
     */
    public static function tables(Connection $connection): array
    {
        $schema = $connection->getSchemaBuilder();

        $tables = array_filter(
            $schema->getTableListing($schema->getCurrentSchemaListing(), false),
            fn (string $table): bool => ! str_starts_with($table, 'sqlite_'),
        );

        sort($tables);

        return array_values($tables);
    }

    /**
     * The tables a backup of this database carries.
     *
     * @return list<string>
     */
    public static function carriedTables(Connection $connection): array
    {
        return array_values(array_filter(
            self::tables($connection),
            fn (string $table): bool => ! in_array($table, self::SKIPPED_TABLES, true),
        ));
    }

    /**
     * The zip entry for a table's data.
     */
    public static function dataEntry(string $table): string
    {
        return self::DATA_PREFIX.$table.self::DATA_EXTENSION;
    }

    /**
     * Whether a table name is safe to use as a file name and in SQL.
     */
    public static function isValidTableName(string $table): bool
    {
        return preg_match('/^\w{1,64}$/', $table) === 1;
    }

    /**
     * How each column of a table is written: 'decimal', 'datetime', 'date',
     * 'binary' or 'plain'. Generated columns are left out, since the database
     * fills them in itself.
     *
     * @return array<string, string>
     */
    public static function columnKinds(Connection $connection, string $table): array
    {
        $kinds = [];

        foreach ($connection->getSchemaBuilder()->getColumns($table) as $column) {
            if (! empty($column['generation'])) {
                continue;
            }

            $type = strtolower((string) $column['type_name']);

            $kinds[$column['name']] = match (true) {
                in_array($type, self::DECIMAL_TYPES, true) => 'decimal',
                in_array($type, self::DATETIME_TYPES, true) => 'datetime',
                $type === 'date' => 'date',
                in_array($type, self::BINARY_TYPES, true) => 'binary',
                default => 'plain',
            };
        }

        return $kinds;
    }

    /**
     * The columns to order a table by: its primary key, or every column if it
     * has none, so the order is the same on every engine.
     *
     * @param  array<string, string>  $columnKinds
     * @return list<string>
     */
    public static function orderColumns(Connection $connection, string $table, array $columnKinds): array
    {
        foreach ($connection->getSchemaBuilder()->getIndexes($table) as $index) {
            if ($index['primary']) {
                return array_values($index['columns']);
            }
        }

        return array_keys($columnKinds);
    }

    /**
     * One row as a line of a data file, newline included.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $columnKinds
     *
     * @throws JsonException If a value can't be written, such as an infinite float
     */
    public static function encodeRow(array $row, array $columnKinds): string
    {
        $encoded = [];

        foreach ($columnKinds as $column => $kind) {
            $encoded[$column] = self::encodeValue($row[$column] ?? null, $kind);
        }

        return json_encode($encoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * One line of a data file back into a row to insert.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException If the line isn't JSON
     */
    public static function decodeRow(string $line): array
    {
        $row = json_decode($line, true, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

        if (! is_array($row) || array_is_list($row) && $row !== []) {
            throw new JsonException('A row is not a JSON object.');
        }

        foreach ($row as $column => $value) {
            if (is_array($value)) {
                if (! isset($value[self::BINARY_MARKER]) || count($value) !== 1 || ! is_string($value[self::BINARY_MARKER])) {
                    throw new JsonException("Column {$column} holds a value this format doesn't use.");
                }

                $decoded = base64_decode($value[self::BINARY_MARKER], true);

                if ($decoded === false) {
                    throw new JsonException("Column {$column} holds damaged binary data.");
                }

                $row[$column] = $decoded;
            }
        }

        return $row;
    }

    private static function encodeValue(mixed $value, string $kind): mixed
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => (int) $value,
            $kind === 'binary' || is_string($value) && ! mb_check_encoding($value, 'UTF-8') => [self::BINARY_MARKER => base64_encode((string) $value)],
            $kind === 'decimal' => self::decimalString($value),
            $kind === 'datetime' && is_string($value) => self::normalizeDatetime($value),
            $kind === 'date' && is_string($value) => self::normalizeDate($value),
            default => $value,
        };
    }

    private static function decimalString(mixed $value): mixed
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            $text = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

            return str_contains($text, 'e') || str_contains($text, 'E')
                ? rtrim(rtrim(sprintf('%.20F', $value), '0'), '.')
                : $text;
        }

        return $value;
    }

    /**
     * "2026-06-28T14:05:00+00:00" or "2026-06-28T14:05" become
     * "2026-06-28 14:05:00" in the app's time zone. Anything else is kept.
     */
    private static function normalizeDatetime(string $value): string
    {
        // Split off a UTC offset or "Z", then check the rest is a date and time.
        $zone = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', $value, $zoneMatch) === 1 ? $zoneMatch[0] : '';
        $local = substr($value, 0, strlen($value) - strlen($zone));

        $isDatetime = preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/', $local, $match) === 1;
        $hasSeconds = ($match[1] ?? '') !== '';
        $hasFraction = ($match[2] ?? '') !== '';

        // Already stored form: no zone, a space separator and seconds.
        if (! $isDatetime || $zone === '' && ! str_contains($local, 'T') && $hasSeconds) {
            return $value;
        }

        try {
            return Carbon::parse($value)
                ->setTimezone((string) config('app.timezone', 'UTC'))
                ->format($hasFraction ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s');
        } catch (\Throwable) {
            return $value;
        }
    }

    /**
     * "2026-06-28 00:00:00" in a date column becomes "2026-06-28".
     */
    private static function normalizeDate(string $value): string
    {
        return preg_match('/^(\d{4}-\d{2}-\d{2})[T ]00:00(:00(\.0+)?)?$/', $value, $match) === 1 ? $match[1] : $value;
    }
}
