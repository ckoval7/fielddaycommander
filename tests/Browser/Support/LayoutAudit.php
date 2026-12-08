<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Browser\Support;

use PHPUnit\Framework\Assert;

/**
 * Runs layout-audit.js in a browser page and fails with every problem it
 * finds, plus any uncaught JavaScript error or rejected promise on the page.
 * One thrown Alpine directive stops every component after it from starting,
 * so a page can look fine while its forms are dead.
 */
final class LayoutAudit
{
    /**
     * @param  object  $page  A Pest browser page, as returned by visit().
     * @param  list<string>  $skip  Checks to skip on this page, by key (javascript, overflow, offscreen, overlapping, covered, spilling, smallTargets, smallFonts, gutter).
     * @return array{url: string, width: int, coarse: bool, problems: array<string, list<string>>}
     */
    public static function assertClean(object $page, array $skip = []): array
    {
        /** @var array{url: string, width: int, coarse: bool, problems: array<string, list<string>>} $result */
        $result = $page->script((string) file_get_contents(__DIR__.'/layout-audit.js'));
        $result['problems'] = ['javascript' => self::javaScriptErrors($page)] + $result['problems'];

        $lines = [];
        foreach ($result['problems'] as $check => $found) {
            if (in_array($check, $skip, true)) {
                continue;
            }
            foreach (array_slice($found, 0, 8) as $problem) {
                $lines[] = "  [{$check}] {$problem}";
            }
            if (count($found) > 8) {
                $lines[] = "  [{$check}] ...and ".(count($found) - 8).' more';
            }
        }

        Assert::assertSame(
            [],
            $lines,
            sprintf(
                "Problems on %s at %dpx (%s):\n%s",
                $result['url'],
                $result['width'],
                $result['coarse'] ? 'touch' : 'mouse',
                implode("\n", $lines),
            ),
        );

        return $result;
    }

    /**
     * Uncaught errors and rejected promises the page has raised so far, as
     * "message (file:line)". Alpine reports a failed directive or expression
     * by rethrowing it, so those land here too. Chrome's "ResizeObserver
     * loop" notice is left out: it only means a resize callback changed
     * layout and the rest waited a frame, which is harmless.
     *
     * @param  object  $page  A Pest browser page, as returned by visit().
     * @return list<string>
     */
    private static function javaScriptErrors(object $page): array
    {
        /** @var list<array{message: string, filename?: string, lineno?: int}> $errors */
        $errors = $page->script('() => window.__pestBrowser?.jsErrors ?? []');

        $errors = array_filter($errors, fn (array $error): bool => ! str_starts_with($error['message'], 'ResizeObserver loop'));

        return array_values(array_map(
            fn (array $error): string => ($error['filename'] ?? '') === ''
                ? $error['message']
                : sprintf('%s (%s:%d)', $error['message'], basename($error['filename']), $error['lineno'] ?? 0),
            $errors,
        ));
    }
}
