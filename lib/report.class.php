<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * What a run found and did, table by table: rows read, changed and refused,
 * values left as they were, a few samples of each table's changes, and the
 * warnings. Lists are capped (the totals stay exact); merge() adds another
 * report to this one, as the run adds each page's once it is committed, and
 * the page adds each step's answer (in JavaScript, the same rules).
 *
 * fatal() is the one error that stops a run: the connection is gone.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class Report
{
    /** Why a table was skipped, in words. */
    public const REASONS = [
        'not_found'      => 'not found in this database',
        'no_primary_key' => 'neither a primary key nor a NOT NULL unique key, and searches that could change a value twice (a replacement holds its search, or regular expressions): left as it was',
        'no_columns'     => 'no text column to search',
        'no_pairs'       => 'its columns cannot take these searches (another character set)',
        'read_error'     => 'MySQL refused to read it',
    ];

    /** What was left as it was, in words. */
    public const SHAPES = [
        'serialized-unreadable' => 'serialized value that does not read back (cut short, or counted in another character set)',
        'json-unsafe'           => 'JSON document this PHP cannot rewrite safely (it cannot write it back byte for byte, or it is nested too deep, or it holds bytes that are not UTF-8)',
        'key-collision'         => 'rewriting the keys would make two keys of one object or array the same, and an entry would be lost',
        'regex-error'           => 'the search failed on this value (a regular expression that backtracks too much, or a value that is not UTF-8)',
        'no-key'                => 'the table has neither a primary key nor a NOT NULL unique key, and these searches could change a value twice: left as it was',
        'serialized-key'        => 'a key of a serialized array holds the search: keys are kept unless « Rewrite keys too » is on',
        'serialized'            => 'serialized value (a part nested too deep, or a C: object, holds the search)',
        'json'                  => 'JSON document (a part nested too deep holds the search)',
        'plain'                 => 'text',
    ];

    /** Unsafe values and refused rows kept at most, each. */
    public const LIST_CAP = 200;

    private int $sampleCap;

    /** @var array<string, array{read: int, changed: int, failed: int, unsafe: int, skipped: ?string, done: bool}> */
    private array $tables = [];

    /** @var array<string, array<int, array<string, string>>> by table */
    private array $samples = [];

    /** @var array<int, array<string, string>> */
    private array $unsafe = [];

    /** @var array<int, array<string, mixed>> */
    private array $failures = [];

    /** @var array<string, true> */
    private array $warnings = [];

    private ?string $fatal = null;

    /** @param int $sampleCap samples kept per table */
    public function __construct(int $sampleCap = 20)
    {
        $this->sampleCap = \max(0, $sampleCap);
    }

    /** An empty report with the same caps. */
    public function blank(): self
    {
        return new self($this->sampleCap);
    }

    /** Make sure $table has its line. */
    public function table(string $table): void
    {
        if (!isset($this->tables[$table])) {
            $this->tables[$table] = ['read' => 0, 'changed' => 0, 'failed' => 0, 'unsafe' => 0, 'skipped' => null, 'done' => false];
        }
    }

    /** Add $n to a count of $table: read, changed, failed or unsafe. */
    public function count(string $table, string $what, int $n = 1): void
    {
        $this->table($table);
        $this->tables[$table][$what] += $n;
    }

    /** $table was skipped (a key of REASONS). */
    public function skip(string $table, string $reason): void
    {
        $this->table($table);
        $this->tables[$table]['skipped'] = $reason;
        $this->tables[$table]['done']    = true;
    }

    /** $table is done. */
    public function finish(string $table): void
    {
        $this->table($table);
        $this->tables[$table]['done'] = true;
    }

    /** A change, for « View changes ». */
    public function sample(string $table, string $column, string $key, string $shape, string $before, string $after): void
    {
        if (\count($this->samples[$table] ?? []) < $this->sampleCap) {
            $this->samples[$table][] = ['column' => $column, 'key' => $key, 'shape' => $shape, 'before' => $before, 'after' => $after];
        }
    }

    /** A value left as it was though it holds a search. */
    public function unsafe(string $table, string $column, string $key, string $shape): void
    {
        $this->count($table, 'unsafe');
        if (\count($this->unsafe) < self::LIST_CAP) {
            $this->unsafe[] = ['table' => $table, 'column' => $column, 'key' => $key, 'shape' => $shape];
        }
    }

    /** $n rows of a table without a key that hold a search: counted, and listed once. */
    public function unsafeRows(string $table, int $n): void
    {
        $this->count($table, 'unsafe', $n);
        if (\count($this->unsafe) < self::LIST_CAP) {
            $this->unsafe[] = ['table' => $table, 'column' => '*', 'key' => $n . ' row(s)', 'shape' => 'no-key'];
        }
    }

    /**
     * A row MySQL refused (or would refuse) to update.
     *
     * @param bool $count false for a second refusal of the same row: listed, not counted again
     */
    public function failure(string $table, string $key, int $errno, string $message, bool $count = true): void
    {
        if ($count) {
            $this->count($table, 'failed');
        }
        if (\count($this->failures) < self::LIST_CAP) {
            $this->failures[] = [
                'table'   => $table,
                'key'     => $key,
                'errno'   => $errno,
                'message' => \strlen($message) > 300 ? \substr($message, 0, 300) . '…' : $message,
            ];
        }
    }

    /** A warning, once. */
    public function warn(string $sentence): void
    {
        $this->warnings[$sentence] = true;
    }

    /** The error that stopped the run. */
    public function fatal(string $sentence): void
    {
        $this->fatal = $sentence;
    }

    /** The error that stopped the run, if any. */
    public function fatalError(): ?string
    {
        return $this->fatal;
    }

    /** Add $other's counts and lists to this report. */
    public function merge(self $other): void
    {
        foreach ($other->tables as $name => $t) {
            // A table named « 123 » is an int key: back to a string.
            $name = (string) $name;
            $this->table($name);
            foreach (['read', 'changed', 'failed', 'unsafe'] as $k) {
                $this->tables[$name][$k] += $t[$k];
            }
            if ($t['skipped'] !== null) {
                $this->tables[$name]['skipped'] = $t['skipped'];
            }
            $this->tables[$name]['done'] = $this->tables[$name]['done'] || $t['done'];
        }
        foreach ($other->samples as $table => $list) {
            foreach ($list as $s) {
                $this->sample((string) $table, $s['column'], $s['key'], $s['shape'], $s['before'], $s['after']);
            }
        }
        foreach ($other->unsafe as $u) {
            if (\count($this->unsafe) < self::LIST_CAP) {
                $this->unsafe[] = $u;
            }
        }
        foreach ($other->failures as $f) {
            if (\count($this->failures) < self::LIST_CAP) {
                $this->failures[] = $f;
            }
        }
        $this->warnings += $other->warnings;
        if ($other->fatal !== null) {
            $this->fatal = $other->fatal;
        }
    }

    /** @return array{read: int, changed: int, failed: int, unsafe: int} the sums over every table */
    public function totals(): array
    {
        $sum = ['read' => 0, 'changed' => 0, 'failed' => 0, 'unsafe' => 0];
        foreach ($this->tables as $t) {
            foreach ($sum as $k => $unused) {
                $sum[$k] += $t[$k];
            }
        }
        return $sum;
    }

    /** @return array{read: int, changed: int, failed: int, unsafe: int, skipped: ?string, done: bool}|null */
    public function tableStats(string $table): ?array
    {
        return $this->tables[$table] ?? null;
    }

    /** @return array<string, mixed> the report as the page and --json receive it */
    public function toArray(): array
    {
        return [
            'tables'   => (object) $this->tables,
            'samples'  => (object) $this->samples,
            'unsafe'   => $this->unsafe,
            'failures' => $this->failures,
            'warnings' => \array_keys($this->warnings),
            'fatal'    => $this->fatal,
            'totals'   => $this->totals(),
        ];
    }
}
