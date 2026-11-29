<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Exceptions\SiteBackupException;
use App\Support\EntrySink;
use Illuminate\Database\Connection;
use JsonException;
use RuntimeException;

/**
 * Writes a database's tables as format 2 data entries, straight into a
 * streamed ZIP (or a folder), so nothing is staged on disk. See
 * PortableBackupFormat for the encoding.
 */
class PortableBackupWriter
{
    /**
     * Lines collected before they're handed to the sink.
     */
    private const int WRITE_BYTES = 65536;

    /**
     * Write one data/<table>.jsonl entry per carried table. The caller makes
     * sure the reads see one consistent snapshot of the database.
     *
     * @return array<string, array{rows: int, sha256: string}> Keyed by table name, sorted
     *
     * @throws SiteBackupException If a table can't be written
     */
    public function write(Connection $connection, EntrySink $sink): array
    {
        $tables = [];

        foreach (PortableBackupFormat::carriedTables($connection) as $table) {
            if (! PortableBackupFormat::isValidTableName($table)) {
                throw new SiteBackupException("The database has a table named \"{$table}\", which a backup can't hold.");
            }

            $tables[$table] = $this->writeTable($connection, $table, $sink);
        }

        return $tables;
    }

    /**
     * @return array{rows: int, sha256: string}
     */
    private function writeTable(Connection $connection, string $table, EntrySink $sink): array
    {
        $columnKinds = PortableBackupFormat::columnKinds($connection, $table);
        $order = PortableBackupFormat::orderColumns($connection, $table, $columnKinds);

        $hash = hash_init('sha256');
        $rows = 0;
        $pending = '';

        try {
            $sink->beginEntry(PortableBackupFormat::dataEntry($table));

            foreach ($this->rowsInOrder($connection, $table, array_keys($columnKinds), $order) as $row) {
                $line = PortableBackupFormat::encodeRow((array) $row, $columnKinds);
                hash_update($hash, $line);
                $rows++;
                $pending .= $line;

                if (strlen($pending) >= self::WRITE_BYTES) {
                    $sink->write($pending);
                    $pending = '';
                }
            }

            $sink->write($pending);
            $sink->endEntry();
        } catch (JsonException $e) {
            throw new SiteBackupException("A value in {$table} can't be written to a backup: {$e->getMessage()}", previous: $e);
        } catch (RuntimeException $e) {
            throw $e instanceof SiteBackupException ? $e : new SiteBackupException("The backup could not write {$table}: {$e->getMessage()}", previous: $e);
        }

        return ['rows' => $rows, 'sha256' => hash_final($hash)];
    }

    /**
     * A table's rows in key order, a chunk at a time. One-column keys page by
     * key, which stays fast on big tables; composite keys (only on small link
     * tables) page by offset.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $order
     * @return iterable<object>
     */
    private function rowsInOrder(Connection $connection, string $table, array $columns, array $order): iterable
    {
        $query = $connection->table($table)->select($columns);

        if (count($order) === 1) {
            return $query->lazyById(PortableBackupFormat::CHUNK, $order[0], $order[0]);
        }

        foreach ($order as $column) {
            $query->orderBy($column);
        }

        return $query->lazy(PortableBackupFormat::CHUNK);
    }
}
