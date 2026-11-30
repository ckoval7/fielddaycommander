<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use JsonException;
use Throwable;

/**
 * Loads format 2 data files into a database migrated to the backup's schema.
 * See PortableBackupFormat for the encoding.
 */
class PortableBackupLoader
{
    /**
     * Statement parameters per insert, kept well under every engine's limit
     * (SQLite allows 32766, MySQL 65535).
     */
    private const int MAX_PARAMETERS = 10000;

    public function __construct(private readonly Migrator $migrator) {}

    /**
     * Names of every migration this install has, oldest first.
     *
     * @return list<string>
     */
    public function migrationNames(): array
    {
        return array_keys($this->migrationFiles());
    }

    /**
     * Run this install's migrations on an empty database, up to and
     * including $schema, so it has exactly the tables the backup was made with.
     */
    public function migrateTo(Connection $connection, string $schema): void
    {
        $files = array_filter(
            $this->migrationFiles(),
            fn (string $name): bool => strcmp($name, $schema) <= 0,
            ARRAY_FILTER_USE_KEY,
        );

        $this->migrator->usingConnection($connection->getName(), function () use ($files): void {
            if (! $this->migrator->repositoryExists()) {
                $this->migrator->getRepository()->createRepository();
            }

            $this->migrator->requireFiles($files = array_values($files));
            $this->migrator->runPending($files);
        });
    }

    /**
     * Replace the rows of every backed-up table with the backup's, with
     * foreign key checks off and in one transaction, then check the counts.
     * The database must already be migrated to the backup's schema.
     *
     * @param  array<string, array{rows: int, sha256: string}>  $tables
     *
     * @throws SiteBackupException With Damaged when the data doesn't fit the tables or the counts are off
     */
    public function load(Connection $connection, string $dataDirectory, array $tables): void
    {
        $existing = PortableBackupFormat::tables($connection);

        foreach (array_keys($tables) as $table) {
            if (! in_array($table, $existing, true)) {
                throw new SiteBackupException("The backup holds a table, {$table}, that its own version of Field Day Commander doesn't have.", SiteBackupError::Damaged);
            }
        }

        $schema = $connection->getSchemaBuilder();
        $schema->disableForeignKeyConstraints();

        try {
            $connection->transaction(function () use ($connection, $dataDirectory, $tables): void {
                foreach ($tables as $table => $expected) {
                    $connection->table($table)->delete();
                    $this->loadTable($connection, $table, $dataDirectory.'/'.$table.PortableBackupFormat::DATA_EXTENSION);
                }

                foreach ($tables as $table => $expected) {
                    $count = $connection->table($table)->count();

                    if ($count !== $expected['rows']) {
                        throw new SiteBackupException("{$table} has {$count} rows after loading but the backup lists {$expected['rows']}.", SiteBackupError::Damaged);
                    }
                }
            });
        } finally {
            $schema->enableForeignKeyConstraints();
        }

        $this->resetSequences($connection, array_keys($tables));
    }

    /**
     * Point each auto-increment counter past the highest loaded id, so the
     * next new row doesn't collide with a restored one.
     *
     * @param  list<string>  $tables
     */
    public function resetSequences(Connection $connection, array $tables): void
    {
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();

        foreach ($tables as $table) {
            foreach ($connection->getSchemaBuilder()->getColumns($table) as $column) {
                if (! $column['auto_increment']) {
                    continue;
                }

                $wrappedTable = $grammar->wrapTable($table);
                $wrappedColumn = $grammar->wrap($column['name']);
                $max = (int) $connection->table($table)->max($column['name']);

                match ($driver) {
                    'mysql', 'mariadb' => $connection->statement("ALTER TABLE {$wrappedTable} AUTO_INCREMENT = ".($max + 1)),
                    'sqlite' => $this->resetSqliteSequence($connection, $table, $max),
                    'pgsql' => $connection->statement(
                        "SELECT setval(pg_get_serial_sequence(?, ?), COALESCE((SELECT MAX({$wrappedColumn}) FROM {$wrappedTable}), 1), (SELECT MAX({$wrappedColumn}) FROM {$wrappedTable}) IS NOT NULL)",
                        [$table, $column['name']],
                    ),
                    default => null,
                };
            }
        }
    }

    private function resetSqliteSequence(Connection $connection, string $table, int $max): void
    {
        $hasSequences = $connection->table('sqlite_master')->where('type', 'table')->where('name', 'sqlite_sequence')->exists();

        if ($hasSequences) {
            $connection->table('sqlite_sequence')->where('name', $table)->update(['seq' => $max]);
        }
    }

    private function loadTable(Connection $connection, string $table, string $path): void
    {
        $columns = array_keys(PortableBackupFormat::columnKinds($connection, $table));
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new SiteBackupException("The data for {$table} could not be read.", SiteBackupError::Damaged);
        }

        $batch = [];
        $keys = null;
        $perInsert = max(1, min(PortableBackupFormat::CHUNK, intdiv(self::MAX_PARAMETERS, max(1, count($columns)))));
        $line = 0;

        try {
            while (($text = fgets($handle)) !== false) {
                $line++;
                $row = PortableBackupFormat::decodeRow($text);
                $rowKeys = array_keys($row);

                if ($keys === null) {
                    $unknown = array_diff($rowKeys, $columns);

                    if ($unknown !== []) {
                        throw new SiteBackupException("The data for {$table} has columns the table doesn't have: ".implode(', ', $unknown).'.', SiteBackupError::Damaged);
                    }

                    $keys = $rowKeys;
                } elseif ($rowKeys !== $keys) {
                    throw new SiteBackupException("Row {$line} of {$table} has different columns from the rows before it.", SiteBackupError::Damaged);
                }

                $batch[] = $row;

                if (count($batch) >= $perInsert) {
                    $connection->table($table)->insert($batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $connection->table($table)->insert($batch);
            }
        } catch (JsonException $e) {
            throw new SiteBackupException("Row {$line} of {$table} is damaged: {$e->getMessage()}", SiteBackupError::Damaged, $e);
        } catch (SiteBackupException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new SiteBackupException("Row {$line} of {$table} could not be loaded: {$e->getMessage()}", SiteBackupError::Damaged, $e);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Migration name => file path, oldest first, from the same folders
     * `php artisan migrate` uses.
     *
     * @return array<string, string>
     */
    private function migrationFiles(): array
    {
        $files = $this->migrator->getMigrationFiles([database_path('migrations'), ...$this->migrator->paths()]);
        ksort($files, SORT_STRING);

        return $files;
    }
}
