<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Finds queries a request runs more than once with the same bindings, for
 * tests that keep busy pages from loading the same rows twice.
 */
final class RepeatedQueries
{
    /**
     * Run the request twice, the first time to warm the caches as on a
     * running server, and return what the second run repeated, as
     * "count × sql bindings".
     *
     * @param  array<string, int>  $allowed  Repeats a page is expected to make: SQL prefix => times it may run.
     * @return list<string>
     */
    public static function during(callable $request, array $allowed = []): array
    {
        $request();
        app()->forgetScopedInstances();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return collect($log)
            ->map(fn (array $query): string => $query['query'].' '.json_encode($query['bindings']))
            ->countBy()
            ->filter(fn (int $count): bool => $count > 1)
            ->reject(function (int $count, string $sql) use ($allowed): bool {
                foreach ($allowed as $prefix => $times) {
                    if (str_starts_with($sql, $prefix) && $count <= $times) {
                        return true;
                    }
                }

                return false;
            })
            ->map(fn (int $count, string $sql): string => "{$count} × {$sql}")
            ->values()
            ->all();
    }
}
