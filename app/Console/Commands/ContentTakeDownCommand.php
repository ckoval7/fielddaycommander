<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Services\ContentTakedown;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * For hosting staff taking down an uploaded file. Exactly one of:
 *
 * --show    prints the item's details and changes nothing.
 * --stream  writes the stored file to stdout, with the JSON on stderr, so
 *           hosting can keep a copy. Trust the bytes only on exit code 0.
 * --remove  deletes it for good, everywhere this install keeps it.
 *
 * With --json, the last line (of stderr, for --stream) is one JSON object:
 * {"ok": true, "item": {...}} for --show, {"ok": true, "bytes"} for --stream,
 * {"ok": true, "removed": {"files", "temporary_uploads", "backups"}} for
 * --remove, or {"ok": false, "code", "error"}. The codes are part of the
 * contract with the hosting control plane: not_found, invalid, failed.
 */
class ContentTakeDownCommand extends Command
{
    protected $signature = 'content:take-down
        {kind : image, equipment-photo or site-logo}
        {id? : The photo or equipment id (not used for site-logo)}
        {--show : Print the details and change nothing}
        {--stream : Write the stored file to standard output}
        {--remove : Delete it for good}
        {--json : Print the result as JSON for hosting}';

    protected $description = 'Find, copy out or permanently remove an uploaded file, for hosting staff taking it down';

    public function handle(ContentTakedown $takedown): int
    {
        $streaming = (bool) $this->option('stream');

        if ($streaming) {
            // Nothing but the file may reach stdout, PHP's own notices included.
            ini_set('display_errors', 'stderr');
        }

        $modes = array_filter([$this->option('show'), $streaming, $this->option('remove')]);
        $kind = (string) $this->argument('kind');
        $id = $this->argument('id');

        if (count($modes) !== 1 || ! in_array($kind, ContentTakedown::KINDS, true) || ($id !== null && ! ctype_digit((string) $id))) {
            return $this->report(['ok' => false, 'code' => 'invalid', 'error' => 'Give one kind, an id where it needs one, and one of --show, --stream or --remove.'], self::INVALID);
        }

        [$result, $exitCode] = $this->perform($takedown, $kind, $id === null ? null : (int) $id, $streaming);

        return $this->report($result, $exitCode);
    }

    /**
     * Run the chosen mode and return its result with the exit code.
     *
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function perform(ContentTakedown $takedown, string $kind, ?int $id, bool $streaming): array
    {
        try {
            $item = $takedown->find($kind, $id);

            if ($item === null || (! $this->option('remove') && ! $item['exists'])) {
                return [['ok' => false, 'code' => 'not_found', 'error' => 'Nothing is stored for that item.'], self::FAILURE];
            }

            return [match (true) {
                (bool) $this->option('show') => ['ok' => true, 'item' => $item],
                $streaming => ['ok' => true, 'bytes' => $this->streamToStdout($takedown, $item)],
                default => ['ok' => true, 'removed' => $takedown->remove($item)],
            }, self::SUCCESS];
        } catch (Throwable $e) {
            report($e);

            return [['ok' => false, 'code' => 'failed', 'error' => $e->getMessage()], self::FAILURE];
        }
    }

    /**
     * @param  array{disk: string, path: string}  $item
     */
    private function streamToStdout(ContentTakedown $takedown, array $item): int
    {
        $stdout = fopen('php://stdout', 'wb');
        $bytes = $takedown->stream($item, $stdout);
        fflush($stdout);

        return $bytes;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result, int $exitCode): int
    {
        $plain = $result['ok'] ? 'Done.' : $result['error'];
        $line = $this->option('json')
            ? (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $plain;

        if ($this->option('stream')) {
            $output = $this->output->getOutput();

            if ($output instanceof ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln($line, OutputInterface::OUTPUT_RAW);
            } else {
                fwrite(STDERR, $line.PHP_EOL);
            }

            return $exitCode;
        }

        if (! $this->option('json') && $this->option('show') && $result['ok']) {
            $this->line((string) json_encode($result['item'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $exitCode;
        }

        $this->line($line);

        return $exitCode;
    }
}
