<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Support;

use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Models\User;
use App\Services\PortableBackupFormat;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * A seeded club database and table-by-table comparisons, for portable
 * backup round trips between engines.
 */
final class PortableBackupFixtures
{
    /**
     * Fill the default connection with a club's worth of data: the reference
     * data and roles a real install has, a few rows from every factory, and
     * values that are easy to get wrong between engines.
     */
    public static function seedClub(): void
    {
        Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);

        foreach (File::files(database_path('factories')) as $file) {
            $model = 'App\\Models\\'.Str::beforeLast($file->getFilename(), 'Factory.php');

            if (class_exists($model) && in_array(HasFactory::class, class_uses_recursive($model), true)) {
                try {
                    $model::factory()->count(3)->create();
                } catch (QueryException) {
                    // Reference data the seeder already filled (bands, modes and so on), or a factory that needs more set up than a few rows of its own.
                }
            }
        }

        $user = User::factory()->create(['call_sign' => 'W1AW', 'first_name' => 'Zoë', 'last_name' => "O'Brien"]);
        $user->assignRole('Operator');

        Contact::factory()->create([
            'callsign' => 'K1ABC',
            'notes' => "Emoji 📻, accents ÀÉÎÕÜ, quotes \"'`, a backslash \\ and\na new line\tand a tab",
            'adif_fields' => '{"b": 1, "a": [1, 2, {"z": null}]}',
            'deleted_at' => now()->subMinute(),
        ]);

        EventConfiguration::query()->first()?->update(['latitude' => 41.714775, 'longitude' => -72.727260, 'public_description' => null]);

        Setting::set('site_name', 'Newington Amateur Radio League');
        Setting::set('site_welcome_message', str_repeat('Long text. ', 2000));

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\Example',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => '{"title":"New Section!"}',
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Every carried table's rows, in key order, in a form that compares
     * equal across engines: decimals without trailing zeros and JSON text
     * decoded (MySQL rewrites JSON columns in its own spacing and key order).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function tables(Connection $connection): array
    {
        $tables = [];

        foreach (PortableBackupFormat::carriedTables($connection) as $table) {
            $kinds = PortableBackupFormat::columnKinds($connection, $table);
            $order = PortableBackupFormat::orderColumns($connection, $table, $kinds);
            $query = $connection->table($table);

            foreach ($order as $column) {
                $query->orderBy($column);
            }

            $tables[$table] = $query->get()
                ->map(fn (object $row): array => self::normalize(json_decode(PortableBackupFormat::encodeRow((array) $row, $kinds), true)))
                ->all();
        }

        return $tables;
    }

    /**
     * A migrated SQLite database file, built once per test process.
     */
    public static function migratedTemplate(): string
    {
        static $template = null;

        if ($template === null) {
            $template = storage_path('framework/testing/portable-template-'.getmypid().'.sqlite');
            File::ensureDirectoryExists(dirname($template));
            File::delete($template);
            touch($template);

            Config::set('database.connections.portable_template', [...config('database.connections.sqlite'), 'database' => $template]);
            Artisan::call('migrate', ['--database' => 'portable_template', '--force' => true]);
            DB::purge('portable_template');
        }

        return $template;
    }

    /**
     * A connection to a SQLite file: a copy of the migrated template, or an
     * empty file.
     */
    public static function sqliteConnection(string $name, string $path, bool $migrated = true): Connection
    {
        File::delete($path);

        if ($migrated) {
            File::copy(self::migratedTemplate(), $path);
        } else {
            touch($path);
        }

        Config::set("database.connections.{$name}", [...config('database.connections.sqlite'), 'database' => $path]);
        DB::purge($name);

        return DB::connection($name);
    }

    /**
     * The MySQL server the round-trip tests use, from BACKUP_TEST_MYSQL_*,
     * or null when none is set up.
     */
    public static function mysqlConnection(string $name): ?Connection
    {
        $host = getenv('BACKUP_TEST_MYSQL_HOST');

        if (! is_string($host) || $host === '') {
            return null;
        }

        Config::set("database.connections.{$name}", [
            ...config('database.connections.mysql'),
            'host' => $host,
            'port' => getenv('BACKUP_TEST_MYSQL_PORT') ?: '3306',
            'database' => getenv('BACKUP_TEST_MYSQL_DATABASE') ?: 'fdc_backup_test',
            'username' => getenv('BACKUP_TEST_MYSQL_USERNAME') ?: 'root',
            'password' => getenv('BACKUP_TEST_MYSQL_PASSWORD') ?: '',
        ]);
        DB::purge($name);

        $connection = DB::connection($name);
        $connection->getSchemaBuilder()->dropAllTables();

        return $connection;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function normalize(array $row): array
    {
        foreach ($row as $column => $value) {
            if (is_string($value) && is_numeric($value) && str_contains($value, '.')) {
                $row[$column] = rtrim(rtrim($value, '0'), '.');
            } elseif (is_string($value) && ($value[0] ?? '') !== '' && in_array($value[0], ['{', '['], true) && json_validate($value)) {
                $row[$column] = json_decode($value, true);
            }
        }

        return $row;
    }
}
