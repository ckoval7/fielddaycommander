<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * The database side of whole-site backups: which connection is backed up,
 * consistent snapshots of it, and SQLite files opened as connections.
 */
class SiteBackupDatabase
{
    /**
     * @param  string|null  $connectionName  The database connection to back up; null for the default
     */
    public function __construct(
        private readonly SqliteDatabaseCopier $copier,
        private readonly ?string $connectionName = null,
    ) {}

    public function connection(): Connection
    {
        return DB::connection($this->connectionName);
    }

    public function isSqliteFile(Connection $connection): bool
    {
        if ($connection->getDriverName() !== 'sqlite') {
            return false;
        }

        $database = (string) $connection->getConfig('database');

        return $database !== '' && $database !== ':memory:' && ! str_contains($database, 'mode=memory');
    }

    /**
     * Run $callback against one unchanging view of the database while the
     * server keeps running. On SQLite it reads a copy made with VACUUM INTO,
     * since a long read transaction there would hold up loggers. Elsewhere it
     * reads inside a repeatable-read transaction, which InnoDB serves from a
     * snapshot without blocking writers.
     *
     * @template TReturn
     *
     * @param  callable(Connection): TReturn  $callback
     * @return TReturn
     */
    public function withSnapshot(callable $callback): mixed
    {
        $connection = $this->connection();

        if ($this->isSqliteFile($connection)) {
            $copy = storage_path('framework/backup-snapshot-'.Str::random(12).'.sqlite');

            try {
                $this->copier->copyTo($connection, $copy);

                return $this->withTemporaryConnection($copy, $callback);
            } finally {
                File::delete($copy);
            }
        }

        if ($connection->getDriverName() === 'sqlite' || $connection->transactionLevel() > 0) {
            return $callback($connection);
        }

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        $connection->beginTransaction();

        try {
            if ($connection->getDriverName() === 'pgsql') {
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }

            return $callback($connection);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Open a SQLite file as a connection of its own for the length of $callback.
     *
     * @template TReturn
     *
     * @param  callable(Connection): TReturn  $callback
     * @return TReturn
     */
    public function withTemporaryConnection(string $database, callable $callback): mixed
    {
        $name = 'site_backup_'.Str::lower(Str::random(10));

        Config::set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'journal_mode' => 'delete',
            'transaction_mode' => 'DEFERRED',
        ]);

        try {
            return $callback(DB::connection($name));
        } finally {
            DB::purge($name);
            Config::set("database.connections.{$name}", null);
        }
    }

    /**
     * The newest migration that has run on a database.
     */
    public function schemaOf(Connection $connection): ?string
    {
        if (! $connection->getSchemaBuilder()->hasTable('migrations')) {
            return null;
        }

        $schema = $connection->table('migrations')->max('migration');

        return is_string($schema) ? $schema : null;
    }
}
