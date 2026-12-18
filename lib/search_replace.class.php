<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * The run: tables one after the other, each read in pages of rows by its
 * primary key (keyset: WHERE (key) > (the last key of the page before)), so
 * memory stays flat on a table of millions of rows.
 *
 * In SLICES: run() stops once $budget seconds are spent, after a whole page,
 * and returns a cursor (the table's place in the list, the last key read).
 * Called again with it, it goes on from there. The page calls it again and
 * again over AJAX (a few seconds each, under any max_execution_time); the
 * command line calls it once, without a budget. Nothing is kept on the
 * server between two calls.
 *
 * Literal searches: only the rows holding one of the searches, in one of its
 * forms, are read (an SQL filter on the bytes of the columns, exact). Regular
 * expressions: every row is read.
 *
 * A changed row gets an UPDATE of the columns that changed only, never the
 * others; a column of the primary key, or a generated one, is never written.
 * A table with no key is rewritten value by value (keyless()).
 * A real run commits each page in its own transaction, then counts it: if
 * the connection is lost in a page, that page is rolled back (InnoDB), the
 * report says so, and the cursor still points before it.
 *
 * A column in another character set than UTF-8 is read and written as its
 * own bytes (CONVERT … USING binary, UNHEX) and takes only the plain ASCII
 * pairs; a binary column (when asked) takes them all.
 *
 * Nothing is backed up here: a backup is the user's to make first.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class SearchReplace
{
    /** The tool's version. */
    public const VERSION = '0.9.0';

    /** The tool's name. */
    public const NAME = 'DB Search & Replace';

    /** Rows per page when none is given. */
    public const DEFAULT_PAGE_SIZE = 500;

    /** The most bytes of old and new values (in hex) one UPDATE of a keyless table carries. */
    private const VALUE_BATCH_BYTES = 1048576;

    private Database $schema;
    private Connector $db;
    private Pairs $pairs;
    private bool $dryRun;
    private int $pageSize;
    private bool $binary;
    private Preview $preview;

    /** @var string[] lower-case « column » or « table.column » */
    private array $include;

    /** @var string[] lower-case « column » or « table.column » */
    private array $exclude;

    /**
     * @param array<string, mixed> $options
     *        dryRun   bool (default true): read and report, write nothing
     *        pageSize int: rows per page (default 500)
     *        include  string[]: only these columns (« col » or « table.col »)
     *        exclude  string[]: never these columns
     *        binary   bool: search binary and blob columns too
     *        preview  int: the longest before/after snippet, in bytes
     */
    public function __construct(Database $schema, Pairs $pairs, array $options = [])
    {
        $this->schema   = $schema;
        $this->db       = $schema->connection();
        $this->pairs    = $pairs;
        $this->dryRun   = !\array_key_exists('dryRun', $options) || (bool) $options['dryRun'];
        $this->pageSize = \max(1, \min(100000, (int) ($options['pageSize'] ?? self::DEFAULT_PAGE_SIZE)));
        $this->binary   = !empty($options['binary']);
        $this->include  = self::columnList($options['include'] ?? []);
        $this->exclude  = self::columnList($options['exclude'] ?? []);
        $this->preview  = new Preview((int) ($options['preview'] ?? 240));
    }

    /**
     * A list of columns as typed (« guid, wp_posts.post_content ») or as an
     * array, made lower-case and trimmed.
     *
     * @param mixed $in
     * @return string[]
     */
    public static function columnList($in): array
    {
        if (\is_string($in)) {
            $in = \preg_split('/[\s,]+/', $in) ?: [];
        }
        $out = [];
        foreach ((array) $in as $c) {
            $c = \strtolower(\trim((string) $c));
            if ($c !== '') {
                $out[] = $c;
            }
        }
        return \array_values(\array_unique($out));
    }

    /**
     * Work through $tables from $cursor for at most $budget seconds.
     *
     * @param string[] $tables in the order they are run
     * @param ?array{table: int, key: ?array<int, string>} $cursor where to start; null: the beginning
     * @param float $budget seconds; 0 for no limit (the command line)
     * @param ?callable $progress progress(string $table, array $stats): after each page
     * @return ?array{table: int, key: ?array<int, string>} where to go on from;
     *         null when every table is done. After a fatal error (see
     *         Report::fatalError()), the place before the page that failed.
     * @throws \InvalidArgumentException a cursor that does not fit $tables
     */
    public function run(array $tables, ?array $cursor, float $budget, Report $report, ?callable $progress = null): ?array
    {
        $tables = \array_values(\array_map('strval', $tables));
        $start  = \microtime(true);
        $index  = 0;
        $key    = null;
        if ($cursor !== null) {
            [$index, $key] = self::checkCursor($cursor, \count($tables));
        }

        while ($index < \count($tables)) {
            $r = $this->table($tables[$index], $key, $report, $start, $budget, $progress);
            if (!$r['done']) {
                return ['table' => $index, 'key' => $r['key']];
            }
            $index++;
            $key = null;
            if ($budget > 0 && $index < \count($tables) && \microtime(true) - $start >= $budget) {
                return ['table' => $index, 'key' => null];
            }
        }
        return null;
    }

    /**
     * $cursor checked against a plan of $count tables.
     *
     * @param array<string, mixed> $cursor
     * @return array{0: int, 1: ?array<int, string>}
     */
    private static function checkCursor(array $cursor, int $count): array
    {
        $index = $cursor['table'] ?? null;
        $key   = $cursor['key'] ?? null;
        if (!\is_int($index) || $index < 0 || $index > $count) {
            throw new \InvalidArgumentException('The place to go on from does not fit the tables of this run.');
        }
        if ($key !== null) {
            if (!\is_array($key) || $key === []) {
                throw new \InvalidArgumentException('The place to go on from does not fit the tables of this run.');
            }
            $key = \array_values(\array_map('strval', $key));
        }
        return [$index, $key];
    }

    /**
     * One table, from after $key (null: from its first row).
     *
     * @param ?array<int, string> $key
     * @return array{done: bool, key: ?array<int, string>}
     */
    private function table(string $name, ?array $key, Report $report, float $start, float $budget, ?callable $progress): array
    {
        $report->table($name);
        try {
            $info = $this->schema->table($name, $this->binary);
        } catch (DbException $e) {
            return $this->failed($name, $e, $key, $report);
        }
        if ($info === null) {
            $report->skip($name, 'not_found');
            return ['done' => true, 'key' => null];
        }
        $columns = $this->columns($info, $report);
        if ($columns === []) {
            $report->skip($name, 'no_columns');
            return ['done' => true, 'key' => null];
        }
        $pairsFor = $this->pairsByColumn($name, $columns, $report);
        if ($pairsFor === []) {
            $report->skip($name, 'no_pairs');
            return ['done' => true, 'key' => null];
        }

        /** @var string[] $pk */
        $pk = $info['pk'];
        $q  = [Database::class, 'quote'];
        $pkList = \implode(', ', \array_map($q, $pk));
        $select = [$pkList];
        foreach (\array_keys($pairsFor) as $col) {
            $col      = (string) $col;
            $select[] = $columns[$col]['mode'] === 'bytes'
                ? 'CONVERT(' . $q($col) . ' USING binary) AS ' . $q($col)
                : $q($col);
        }

        // The filter: the rows holding a search in one of its forms.
        $filter       = '';
        $filterParams = [];
        if (!$this->pairs->isRegex()) {
            $likes = [];
            foreach ($pairsFor as $col => $colPairs) {
                foreach ($colPairs->needles() as $needle) {
                    $likes[]        = 'CONVERT(' . $q((string) $col) . " USING binary) LIKE ? ESCAPE '!'";
                    $filterParams[] = '%' . \strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                }
            }
            $filter = $likes === [] ? '' : '(' . \implode(' OR ', $likes) . ')';
        }

        if ($pk === []) {
            return $this->keyless($name, $columns, $pairsFor, $key, $filter, $filterParams, $report, $start, $budget, $progress);
        }
        if ($key !== null && \count($key) !== \count($pk)) {
            throw new \InvalidArgumentException('The place to go on from does not fit the key of table « ' . $name . ' ».');
        }

        $base   = 'SELECT ' . \implode(', ', $select) . ' FROM ' . $q($name);
        $order  = ' ORDER BY ' . $pkList . ' LIMIT ' . $this->pageSize;
        $first  = $base . ($filter !== '' ? ' WHERE ' . $filter : '') . $order;
        $seek   = $base . ' WHERE (' . $pkList . ') > (' . \implode(', ', $info['keyParams']) . ')'
                . ($filter !== '' ? ' AND ' . $filter : '') . $order;

        while (true) {
            try {
                $rows = $key === null
                    ? $this->db->select($first, $filterParams)
                    : $this->db->select($seek, \array_merge($key, $filterParams));
            } catch (DbException $e) {
                return $this->failed($name, $e, $key, $report);
            }
            if ($rows === []) {
                break;
            }
            $last = $rows[\count($rows) - 1];
            $next = [];
            foreach ($pk as $p) {
                $next[] = (string) ($last[$p] ?? '');
            }
            // The next page starts after the last key of this one: a page that
            // does not move on would be read again and again (a key MySQL does
            // not give back as it compares it).
            if ($key !== null && $next === $key) {
                $report->fatal(\sprintf(
                    'The rows of table « %s » do not move on by their key (%s): after %s, MySQL gave the same key again. The run stopped there rather than read the same rows again.',
                    $name,
                    \implode(', ', $pk),
                    self::describeKey(\array_combine($pk, $key) ?: [])
                ));
                return ['done' => false, 'key' => $key];
            }

            $page = $report->blank();
            if (!$this->dryRun) {
                try {
                    $this->db->begin();
                } catch (DbException $e) {
                    return $this->failed($name, $e, $key, $report);
                }
            }
            try {
                foreach ($rows as $row) {
                    $this->row($name, $row, $pk, $info['keyParams'], $columns, $pairsFor, $page);
                }
                if (!$this->dryRun) {
                    $this->db->commit();
                }
            } catch (DbException $e) {
                if (!$this->dryRun) {
                    try {
                        $this->db->rollback();
                    } catch (\Throwable $ignored) {
                        // The connection is gone: MySQL rolls the page back itself.
                    }
                }
                $report->fatal(\sprintf(
                    'MySQL stopped the run on table « %s » (error %d: %s).%s A rewritten value larger than max_allowed_packet is the usual cause.',
                    $name,
                    $e->errno(),
                    $e->getMessage(),
                    $this->dryRun ? '' : ' The page in progress was rolled back: the rows before it are changed, the others are not.'
                ));
                return ['done' => false, 'key' => $key];
            }
            $report->merge($page);
            $key = $next;
            if ($progress !== null) {
                $progress($name, (array) $report->tableStats($name));
            }
            if (\count($rows) < $this->pageSize) {
                break;
            }
            if ($budget > 0 && \microtime(true) - $start >= $budget) {
                return ['done' => false, 'key' => $key];
            }
        }

        $report->finish($name);
        return ['done' => true, 'key' => null];
    }

    /**
     * A table without a key, rewritten VALUE BY VALUE. What a value becomes
     * depends on the value alone, so every row holding exactly a value V in a
     * column takes the same new value W: UPDATE … SET c = W WHERE c is V,
     * byte for byte. Duplicate rows all follow; a row the live site changed
     * meanwhile no longer equals V and is left; the other columns are never
     * written.
     *
     * Columns one after the other, each read in pages of its distinct values
     * holding a search, in the order of their SHA-256 (GROUP BY, with the
     * number of rows of each): the cursor is [column, last hash]. A value
     * written can be met again further on, so only pairs that change nothing
     * the second time (Pairs::idempotent(): the Domain mode always) run so;
     * with others, or regular expressions, the table is left and its rows
     * holding a search are counted (keylessLeft()). The counts of such a
     * table are per column.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, Pairs> $pairsFor
     * @param ?array<int, string> $key [column, last hash], or null: from the start
     * @param array<int, string> $filterParams
     * @return array{done: bool, key: ?array<int, string>}
     */
    private function keyless(string $name, array $columns, array $pairsFor, ?array $key, string $filter, array $filterParams, Report $report, float $start, float $budget, ?callable $progress): array
    {
        $byValue = !$this->pairs->isRegex();
        foreach ($pairsFor as $colPairs) {
            $byValue = $byValue && $colPairs->idempotent();
        }
        if (!$byValue) {
            return $this->keylessLeft($name, $filter, $filterParams, $report);
        }

        $q     = [Database::class, 'quote'];
        $cols  = \array_map('strval', \array_keys($pairsFor));
        $index = 0;
        $after = '';
        if ($key !== null) {
            $found = \count($key) === 2 ? \array_search($key[0], $cols, true) : false;
            if ($found === false || \preg_match('/^(?:[0-9a-f]{64})?$/', (string) $key[1]) !== 1) {
                throw new \InvalidArgumentException('The place to go on from does not fit table « ' . $name . ' ».');
            }
            $index = (int) $found;
            $after = (string) $key[1];
        }
        $report->warn(\sprintf(
            '%s has neither a primary key nor a NOT NULL unique key: it is rewritten value by value (every row holding the same value takes the same new one), and its counts are per column.',
            $name
        ));

        for (; $index < \count($cols); $index++, $after = '') {
            $col      = $cols[$index];
            $c        = $columns[$col];
            $colPairs = $pairsFor[$col];
            $bin      = 'CONVERT(' . $q($col) . ' USING binary)';
            $likes    = [];
            $params   = [];
            foreach ($colPairs->needles() as $needle) {
                $likes[]  = $bin . " LIKE ? ESCAPE '!'";
                $params[] = '%' . \strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
            if ($likes === []) {
                continue;
            }
            $sql = 'SELECT SHA2(' . $bin . ', 256) AS h, COUNT(*) AS n, MIN(' . $bin . ') AS v FROM ' . $q($name)
                . ' WHERE (' . \implode(' OR ', $likes) . ') AND SHA2(' . $bin . ', 256) > ?'
                . ' GROUP BY h ORDER BY h LIMIT ' . $this->pageSize;

            while (true) {
                try {
                    $groups = $this->db->select($sql, \array_merge($params, [$after]));
                } catch (DbException $e) {
                    return $this->failed($name, $e, [$col, $after], $report);
                }
                if ($groups === []) {
                    break;
                }
                // SHA2() is NULL on a server built without it: every value would
                // fall in one group. A page that does not move on is never read twice.
                $last = (string) ($groups[\count($groups) - 1]['h'] ?? '');
                if (\preg_match('/^[0-9a-f]{64}$/', $last) !== 1 || \strcmp($last, $after) <= 0) {
                    $report->fatal(\sprintf(
                        'Table « %s » has no key, and MySQL could not order the values of « %s » by their SHA-256 (SHA2() %s): the run stopped there rather than rewrite them blindly.',
                        $name,
                        $col,
                        $last === '' ? 'gave nothing' : 'did not move on'
                    ));
                    return ['done' => false, 'key' => [$col, $after]];
                }

                $page    = $report->blank();
                $changes = [];
                foreach ($groups as $g) {
                    $value = (string) ($g['v'] ?? '');
                    $rows  = (int) ($g['n'] ?? 0);
                    if ($value === '' || $rows < 1) {
                        continue;
                    }
                    $label = 'no key, ' . $rows . ' row' . ($rows > 1 ? 's' : '');
                    $page->count($name, 'read', $rows);
                    $r = ValueReplacer::replaceIn($value, $colPairs, $c['mode'] === 'bytes' ? (string) $c['charset'] : '');
                    if ($r['unsafe']) {
                        $page->unsafe($name, $col, $label, $r['shape']);
                    }
                    if (!$r['modified']) {
                        continue;
                    }
                    $limit  = (int) ($c['limit'] ?? 0);
                    $length = $limit > 0 ? Database::length($r['value'], $c) : null;
                    if ($length !== null && $length > $limit) {
                        $page->failure($name, $label, 1406, \sprintf(
                            'the new value of « %s » is %d %s long; the column takes %d. Left as it was.',
                            $col,
                            $length,
                            $c['limitUnit'] === 'chars' ? 'characters' : 'bytes',
                            $limit
                        ));
                        continue;
                    }
                    [$before, $now] = $this->preview->pair($value, $r['value'], (string) $c['charset']);
                    $page->sample($name, $col, $label, $r['shape'], $before, $now);
                    $changes[] = [$value, $r['value'], $rows, $label];
                }

                if ($this->dryRun) {
                    foreach ($changes as $change) {
                        $page->count($name, 'changed', $change[2]);
                    }
                } elseif ($changes !== []) {
                    try {
                        $this->db->begin();
                        $this->writeValues($name, $col, $c, $changes, $page);
                        $this->db->commit();
                    } catch (DbException $e) {
                        try {
                            $this->db->rollback();
                        } catch (\Throwable $ignored) {
                            // The connection is gone: MySQL rolls the page back itself.
                        }
                        $report->fatal(\sprintf(
                            'MySQL stopped the run on table « %s » (error %d: %s). The page in progress was rolled back: the values before it are changed, the others are not.',
                            $name,
                            $e->errno(),
                            $e->getMessage()
                        ));
                        return ['done' => false, 'key' => [$col, $after]];
                    }
                }
                $report->merge($page);
                $after = $last;
                if ($progress !== null) {
                    $progress($name, (array) $report->tableStats($name));
                }
                if (\count($groups) < $this->pageSize) {
                    break;
                }
                if ($budget > 0 && \microtime(true) - $start >= $budget) {
                    return ['done' => false, 'key' => [$col, $after]];
                }
            }
            if ($budget > 0 && $index + 1 < \count($cols) && \microtime(true) - $start >= $budget) {
                return ['done' => false, 'key' => [$cols[$index + 1], '']];
            }
        }

        $report->finish($name);
        return ['done' => true, 'key' => null];
    }

    /**
     * Write a page of a keyless table's values, VALUE_BATCH_BYTES of them at
     * a time in one UPDATE (one scan of a table that has no index); a batch
     * MySQL refuses is written again value by value, to say which.
     *
     * @param array<string, mixed> $c
     * @param array<int, array{0: string, 1: string, 2: int, 3: string}> $changes [old, new, rows, label]
     * @throws DbException when the connection cannot go on
     */
    private function writeValues(string $table, string $col, array $c, array $changes, Report $page): void
    {
        $batches = [];
        $batch   = [];
        $bytes   = 0;
        foreach ($changes as $change) {
            $size = 2 * (\strlen($change[0]) + \strlen($change[1]));
            if ($batch !== [] && $bytes + $size > self::VALUE_BATCH_BYTES) {
                $batches[] = $batch;
                $batch     = [];
                $bytes     = 0;
            }
            $batch[] = $change;
            $bytes  += $size;
        }
        $batches[] = $batch;

        foreach ($batches as $batch) {
            try {
                $page->count($table, 'changed', $this->updateValues($table, $col, $c, $batch));
                continue;
            } catch (DbException $e) {
                if ($e->isFatal()) {
                    throw $e;
                }
                if (\count($batch) === 1) {
                    $page->failure($table, $batch[0][3], $e->errno(), $e->getMessage());
                    continue;
                }
            }
            foreach ($batch as $change) {
                try {
                    $page->count($table, 'changed', $this->updateValues($table, $col, $c, [$change]));
                } catch (DbException $e) {
                    if ($e->isFatal()) {
                        throw $e;
                    }
                    $page->failure($table, $change[3], $e->errno(), $e->getMessage());
                }
            }
        }
    }

    /**
     * UPDATE table SET col = CASE col WHEN old THEN new … END WHERE col IN
     * (old, …), the old values compared byte for byte; the rows changed.
     *
     * @param array<string, mixed> $c
     * @param array<int, array{0: string, 1: string, 2: int, 3: string}> $batch
     */
    private function updateValues(string $table, string $col, array $c, array $batch): int
    {
        $bin    = 'CONVERT(' . Database::quote($col) . ' USING binary)';
        $bytes  = $c['mode'] === 'bytes';
        $when   = [];
        $in     = [];
        $params = [];
        $olds   = [];
        foreach ($batch as $change) {
            $when[]   = 'WHEN UNHEX(?) THEN ' . ($bytes ? 'UNHEX(?)' : '?');
            $params[] = \bin2hex($change[0]);
            $params[] = $bytes ? \bin2hex($change[1]) : $change[1];
            $in[]     = 'UNHEX(?)';
            $olds[]   = \bin2hex($change[0]);
        }
        return $this->db->execute(
            'UPDATE ' . Database::quote($table) . ' SET ' . Database::quote($col) . ' = CASE ' . $bin . ' ' . \implode(' ', $when) . ' END'
            . ' WHERE ' . $bin . ' IN (' . \implode(', ', $in) . ')',
            \array_merge($params, $olds)
        );
    }

    /**
     * A table without a key that cannot be rewritten value by value (a
     * replacement holds its search, or regular expressions): left. Its rows
     * holding a search are counted (all its rows with regular expressions),
     * and a warning says so: a table never hides what it holds.
     *
     * @param array<int, string> $filterParams
     * @return array{done: bool, key: ?array<int, string>}
     */
    private function keylessLeft(string $name, string $filter, array $filterParams, Report $report): array
    {
        $report->skip($name, 'no_primary_key');
        try {
            $rows = $this->db->select('SELECT COUNT(*) AS n FROM ' . Database::quote($name) . ($filter !== '' ? ' WHERE ' . $filter : ''), $filter !== '' ? $filterParams : []);
        } catch (DbException $e) {
            return $this->failed($name, $e, null, $report);
        }
        $n = (int) ($rows[0]['n'] ?? 0);
        if ($n > 0) {
            $report->unsafeRows($name, $n);
            $report->warn($this->pairs->isRegex()
                ? \sprintf('%s has neither a primary key nor a NOT NULL unique key: with regular expressions its %d row(s) were not read (a pattern may match again what it wrote, so it is not rewritten value by value). Add a primary key to it, or use plain searches.', $name, $n)
                : \sprintf('%s has neither a primary key nor a NOT NULL unique key, and a replacement contains its search (a value rewritten value by value could be changed twice): %d row(s) hold a search and were left as they were. Add a primary key to it, or change them by hand.', $name, $n));
        }
        return ['done' => true, 'key' => null];
    }

    /**
     * One row: each column rewritten; the changed ones written (real run).
     *
     * @param array<string, ?string> $row
     * @param string[] $pk
     * @param string[] $keyParams
     * @param array<string, array<string, string>> $columns
     * @param array<string, Pairs> $pairsFor
     * @throws DbException when the connection cannot go on
     */
    private function row(string $table, array $row, array $pk, array $keyParams, array $columns, array $pairsFor, Report $page): void
    {
        $keyValues = [];
        foreach ($pk as $p) {
            $keyValues[$p] = (string) ($row[$p] ?? '');
        }
        $page->count($table, 'read');

        $new     = [];
        $refused = false;
        foreach ($pairsFor as $col => $colPairs) {
            $col     = (string) $col;
            $current = $row[$col] ?? null;
            if (!\is_string($current) || $current === '') {
                continue;
            }
            $r = ValueReplacer::replaceIn($current, $colPairs, $columns[$col]['mode'] === 'bytes' ? (string) $columns[$col]['charset'] : '');
            if ($r['unsafe']) {
                $page->unsafe($table, $col, self::describeKey($keyValues), $r['shape']);
            }
            if (!$r['modified']) {
                continue;
            }
            // Too long for its column: MySQL would refuse it (or, without
            // strict mode, cut it short). Said now, in a dry run too, and the
            // row's other columns still go.
            $limit  = (int) ($columns[$col]['limit'] ?? 0);
            $length = $limit > 0 ? Database::length($r['value'], $columns[$col]) : null;
            if ($length !== null && $length > $limit) {
                $page->failure($table, self::describeKey($keyValues), 1406, \sprintf(
                    'the new value of « %s » is %d %s long; the column takes %d. Left as it was.',
                    $col,
                    $length,
                    $columns[$col]['limitUnit'] === 'chars' ? 'characters' : 'bytes',
                    $limit
                ), !$refused);
                $refused = true;
                continue;
            }
            $new[$col] = $r['value'];
            [$before, $after] = $this->preview->pair($current, $r['value'], $columns[$col]['charset']);
            $page->sample($table, $col, self::describeKey($keyValues), $r['shape'], $before, $after);
        }
        if ($new === []) {
            return;
        }
        if ($this->dryRun) {
            $page->count($table, 'changed');
            return;
        }

        $set    = [];
        $params = [];
        foreach ($new as $col => $value) {
            $col = (string) $col;
            if ($columns[$col]['mode'] === 'bytes') {
                $set[]    = Database::quote($col) . ' = UNHEX(?)';
                $params[] = \bin2hex($value);
            } else {
                $set[]    = Database::quote($col) . ' = ?';
                $params[] = $value;
            }
        }
        $where = [];
        foreach ($pk as $i => $p) {
            $where[]  = Database::quote($p) . ' = ' . $keyParams[$i];
            $params[] = $keyValues[$p];
        }
        try {
            $this->db->execute(
                'UPDATE ' . Database::quote($table) . ' SET ' . \implode(', ', $set) . ' WHERE ' . \implode(' AND ', $where),
                $params
            );
            $page->count($table, 'changed');
        } catch (DbException $e) {
            if ($e->isFatal()) {
                throw $e;
            }
            $page->failure($table, self::describeKey($keyValues), $e->errno(), $e->getMessage(), !$refused);
        }
    }

    /**
     * The columns of a table a run reads, name => column: the rewritable
     * ones, less those excluded, within those included.
     *
     * @param array<string, mixed> $info
     * @return array<string, array<string, string>>
     */
    private function columns(array $info, Report $report): array
    {
        $table = (string) $info['name'];
        $lt    = \strtolower($table);
        $out   = [];
        $none  = [];
        foreach ($info['columns'] as $c) {
            $lc = \strtolower($c['name']);
            if (\in_array($lc, $this->exclude, true) || \in_array($lt . '.' . $lc, $this->exclude, true)) {
                continue;
            }
            if ($this->include !== [] && !\in_array($lc, $this->include, true) && !\in_array($lt . '.' . $lc, $this->include, true)) {
                continue;
            }
            if ($c['mode'] === 'none') {
                $none[] = $c['name'] . ' (' . $c['charset'] . ')';
                continue;
            }
            $out[$c['name']] = $c;
        }
        if ($none !== []) {
            $report->warn($table . ': ' . \implode(', ', $none) . ' left out: a search typed in UTF-8 cannot match UTF-16 or UTF-32.');
        }
        return $out;
    }

    /**
     * The pairs each column takes: all of them for a UTF-8 or a binary
     * column, the plain ASCII ones for a column in another character set
     * (with one warning per table for the others). A column left with no pair
     * is dropped.
     *
     * @param array<string, array<string, string>> $columns
     * @return array<string, Pairs>
     */
    private function pairsByColumn(string $table, array $columns, Report $report): array
    {
        [$ascii, $dropped] = $this->pairs->asciiOnly();
        $out   = [];
        $other = [];
        $hosts = $this->pairs->hostPairs();
        foreach ($columns as $col => $c) {
            $col = (string) $col;
            // WordPress multisite finds a site by the bare host in wp_blogs.domain
            // and wp_site.domain: in the Domain mode, those take the host itself.
            if ($hosts !== null && \strtolower($col) === 'domain' && \preg_match('/(^|_)(blogs|site)$/i', $table) === 1) {
                $out[$col] = $hosts;
                $settings = (array) $this->pairs->domainSettings();
                $report->warn($table . '.' . $col . ': a value that is the old domain (« ' . $settings['old'] . ' », its www.'
                    . (!empty($settings['subdomains']) ? ' or one of its subdomains' : '')
                    . ') becomes the new one: the domain column of a WordPress multisite.');
                continue;
            }
            if ($c['mode'] !== 'bytes' || $c['charset'] === 'binary') {
                $out[$col] = $this->pairs;
                continue;
            }
            $other[] = $col . ' (' . $c['charset'] . ')';
            if (!$ascii->isEmpty()) {
                $out[$col] = $ascii;
            }
        }
        if ($other !== [] && $dropped !== []) {
            $report->warn($table . ': ' . \implode(', ', $other) . ' took only the plain ASCII searches; not applied there: '
                . \implode(', ', \array_map(static function (array $p): string {
                    return '« ' . $p[0] . ' »';
                }, $dropped)) . '.');
        }
        return $out;
    }

    /**
     * A table MySQL refused to read: fatal when the connection is gone, else
     * a warning and the next table.
     *
     * @param ?array<int, string> $key
     * @return array{done: bool, key: ?array<int, string>}
     */
    private function failed(string $table, DbException $e, ?array $key, Report $report): array
    {
        if ($e->isFatal()) {
            $report->fatal(\sprintf('MySQL stopped the run on table « %s » (error %d: %s).', $table, $e->errno(), $e->getMessage()));
            return ['done' => false, 'key' => $key];
        }
        $report->warn(\sprintf('%s: MySQL refused to read it (error %d: %s); the rest of it was left.', $table, $e->errno(), $e->getMessage()));
        $report->skip($table, 'read_error');
        return ['done' => true, 'key' => null];
    }

    /**
     * A row's key for the report, « id=42 » or « a=1, b=x », each value cut
     * at 40 bytes.
     *
     * @param array<string, string> $keyValues
     */
    public static function describeKey(array $keyValues): string
    {
        $parts = [];
        foreach ($keyValues as $p => $v) {
            $parts[] = $p . '=' . self::describeValue((string) $v);
        }
        return $parts === [] ? '(no key)' : \implode(', ', $parts);
    }

    /**
     * Key values for the eye, « 42, x »: each cut at 40 bytes, a binary one in hex.
     *
     * @param array<int, string> $values
     */
    public static function describeValues(array $values): string
    {
        return \implode(', ', \array_map(static function ($v): string {
            return self::describeValue((string) $v);
        }, $values));
    }

    /** One key value for the eye. */
    private static function describeValue(string $v): string
    {
        $v = \preg_match('//u', $v) === 1 ? $v : '0x' . \bin2hex(\substr($v, 0, 20));
        return \strlen($v) > 40 ? Preview::cut($v, 0, 40, true) . '…' : $v;
    }
}
