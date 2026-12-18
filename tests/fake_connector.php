<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * An in-memory MySQL stand-in for DB Search & Replace's engine: a Connector
 * that understands exactly the SQL the engine sends (Database::describe(),
 * SearchReplace's keyset SELECT, the LIKE ... ESCAPE '!' filter, CAST,
 * CONVERT ... USING binary, UNHEX, the UPDATE, transactions), so Database and
 * SearchReplace can be tested end to end without a server.
 *
 * Faithful where it matters to the engine's promises:
 *   - LIKE is real LIKE (%, _ and the escape character), on bytes;
 *   - a key compared through CAST(? AS DECIMAL) is compared exactly, one
 *     compared through a bare « ? » against an integer column as a DOUBLE
 *     (what MySQL does with a string against an integer);
 *   - a latin1 column stores latin1 bytes: read as UTF-8 unless CONVERTed to
 *     binary, written from UTF-8 unless through UNHEX;
 *   - strict mode (after a SET ... STRICT_ALL_TABLES) refuses a value too long
 *     for its column (1406); without it the value is CUT SHORT, as MySQL does;
 *   - begin() inside a transaction commits it first; close() and a lost
 *     connection roll back what is not committed;
 *   - $failWhen can inject a DbException on any statement.
 * Every statement is logged ($log) for assertions.
 *
 * PHP 7.4 to 8.5. Load the engine's lib/autoload.php first.
 */

namespace Astral360\SearchReplace\Testing;

\PHP_SAPI === 'cli' || exit;

use Astral360\SearchReplace\Connector;
use Astral360\SearchReplace\DbException;

final class FakeConnector implements Connector
{
    private const INTEGER_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'];

    /** @var string */
    public $database;

    /**
     * @var array<string, array{engine: string, rows_estimate?: int, columns: array<string, array<string, mixed>>,
     *      indexes: array<string, array{columns: string[], unique: bool}>, rows: array<int, array<string, ?string>>,
     *      view?: bool, collation?: string}>
     */
    public $tables = [];

    /** @var array<int, array{sql: string, params: array<int, mixed>}> */
    public $log = [];

    /** @var bool */
    public $strict = false;

    /** @var ?callable fn(string $sql, array $params, FakeConnector $c): ?DbException */
    public $failWhen = null;

    /** @var bool */
    public $closed = false;

    /** @var ?array<string, mixed> the tables before the transaction in progress */
    private $snapshot = null;

    /** @var string[] warnings of truncation (non-strict mode) */
    public $truncations = [];

    /** @var int */
    public $commits = 0;

    /** @var int */
    public $rollbacks = 0;

    /**
     * @param array<string, array<string, mixed>> $tables see the property; columns: name => [type, charset,
     *        maxChars, maxBytes, extra, nullable]; indexes: name => [columns, unique]
     */
    public function __construct(string $database, array $tables)
    {
        $this->database = $database;
        foreach ($tables as $name => $t) {
            $cols = [];
            foreach ($t['columns'] as $cname => $c) {
                $type = strtolower((string) ($c['type'] ?? 'varchar'));
                $isText = in_array($type, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json', 'enum', 'set'], true);
                $charset = $isText ? strtolower((string) ($c['charset'] ?? 'utf8mb4')) : null;
                $maxBytes = $c['maxBytes'] ?? null;
                if ($maxBytes === null) {
                    $defaults = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295,
                        'tinyblob' => 255, 'blob' => 65535, 'mediumblob' => 16777215, 'longblob' => 4294967295, 'json' => 4294967295];
                    if (isset($defaults[$type])) {
                        $maxBytes = $defaults[$type];
                    } elseif (isset($c['maxChars'])) {
                        $maxBytes = (int) $c['maxChars'] * ($charset === 'utf8mb4' ? 4 : 1);
                    }
                }
                $cols[(string) $cname] = [
                    'type'     => $type,
                    'charset'  => $charset,
                    'maxChars' => $c['maxChars'] ?? (in_array($type, ['tinytext', 'text', 'mediumtext', 'longtext'], true) && $maxBytes !== null ? (int) floor($maxBytes / ($charset === 'utf8mb4' ? 4 : 1)) : null),
                    'maxBytes' => $maxBytes,
                    'scale'    => $c['scale'] ?? (in_array($type, self::INTEGER_TYPES, true) ? 0 : null),
                    'extra'    => (string) ($c['extra'] ?? ''),
                    'nullable' => (bool) ($c['nullable'] ?? true),
                ];
            }
            $indexes = [];
            foreach ($t['indexes'] ?? [] as $iname => $i) {
                $indexes[(string) $iname] = ['columns' => array_values($i['columns']), 'unique' => (bool) ($i['unique'] ?? true)];
            }
            $rows = [];
            foreach ($t['rows'] ?? [] as $r) {
                $row = [];
                foreach ($cols as $cname => $c) {
                    $row[$cname] = array_key_exists($cname, $r) ? ($r[$cname] === null ? null : (string) $r[$cname]) : null;
                }
                $rows[] = $row;
            }
            $this->tables[(string) $name] = [
                'engine'    => (string) ($t['engine'] ?? 'InnoDB'),
                'columns'   => $cols,
                'indexes'   => $indexes,
                'rows'      => $rows,
                'view'      => (bool) ($t['view'] ?? false),
                'collation' => (string) ($t['collation'] ?? 'bin'),
            ];
        }
    }

    public function driver(): string
    {
        return 'fake';
    }

    public function serverVersion(): string
    {
        return '8.0.99-fake';
    }

    /** The statements of a kind in the log: 'SELECT', 'UPDATE', 'SET'... */
    public function statements(string $verb): array
    {
        return array_values(array_filter($this->log, static function (array $e) use ($verb): bool {
            return stripos(ltrim($e['sql']), $verb) === 0;
        }));
    }

    /** The rows of a table (as stored: latin1 columns as latin1 bytes). */
    public function rows(string $table): array
    {
        return $this->tables[$table]['rows'];
    }

    public function select(string $sql, array $params = []): array
    {
        $this->guard($sql, $params);
        $s = trim($sql);
        if (preg_match('/^SELECT DATABASE\(\) AS db$/i', $s) === 1) {
            return [['db' => $this->database === '' ? null : $this->database]];
        }
        if (preg_match('/^SHOW DATABASES$/i', $s) === 1) {
            return [['Database' => 'information_schema'], ['Database' => $this->database], ['Database' => 'mysql']];
        }
        if (stripos($s, 'information_schema.TABLES') !== false) {
            return $this->isTables($params);
        }
        if (stripos($s, 'information_schema.STATISTICS') !== false) {
            return $this->isStatistics($params);
        }
        if (stripos($s, 'information_schema.COLUMNS') !== false) {
            return $this->isColumns($s, $params);
        }
        $q = new FakeSql($s);
        return $this->runSelect($q, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->guard($sql, $params);
        $s = trim($sql);
        if (stripos($s, 'SET SESSION') === 0) {
            if (strpos($s, 'STRICT_ALL_TABLES') !== false) {
                $this->strict = true;
            }
            return 0;
        }
        $q = new FakeSql($s);
        return $this->runUpdate($q, $params);
    }

    public function begin(): void
    {
        $this->guard('BEGIN', []);
        if ($this->snapshot !== null) {
            // MySQL: START TRANSACTION commits the transaction in progress.
            $this->commits++;
        }
        $this->snapshot = $this->tables;
    }

    public function commit(): void
    {
        $this->guard('COMMIT', []);
        $this->snapshot = null;
        $this->commits++;
    }

    public function rollback(): void
    {
        $this->guard('ROLLBACK', []);
        if ($this->snapshot !== null) {
            $this->tables   = $this->snapshot;
            $this->snapshot = null;
        }
        $this->rollbacks++;
    }

    public function close(): void
    {
        // Disconnecting rolls back what was not committed.
        if ($this->snapshot !== null) {
            $this->tables   = $this->snapshot;
            $this->snapshot = null;
            $this->rollbacks++;
        }
        $this->closed = true;
    }

    /** Simulate a lost connection: what is not committed is gone. */
    public function loseConnection(): void
    {
        if ($this->snapshot !== null) {
            $this->tables   = $this->snapshot;
            $this->snapshot = null;
        }
    }

    // ------------------------------------------------------------------ internals

    private function guard(string $sql, array $params): void
    {
        if ($this->closed) {
            throw new DbException('MySQL server has gone away (closed)', 2006);
        }
        $this->log[] = ['sql' => $sql, 'params' => $params];
        if ($this->failWhen !== null) {
            $e = ($this->failWhen)($sql, $params, $this);
            if ($e instanceof DbException) {
                if ($e->isFatal()) {
                    $this->loseConnection();
                }
                throw $e;
            }
        }
        foreach ($params as $p) {
            if ($p !== null && !is_string($p) && !is_int($p)) {
                throw new \LogicException('A parameter that is neither a string, an int nor null: ' . gettype($p));
            }
        }
    }

    private function isTables(array $params): array
    {
        [$schema, $only] = [$params[0] ?? null, $params[1] ?? null];
        if ($schema !== $this->database) {
            return [];
        }
        $names = array_keys($this->tables);
        usort($names, 'strcmp');
        $out = [];
        foreach ($names as $n) {
            $n = (string) $n;
            if (($only !== null && $n !== $only) || $this->tables[$n]['view']) {
                continue;
            }
            $out[] = ['TABLE_NAME' => $n, 'TABLE_ROWS' => (string) count($this->tables[$n]['rows']),
                'SIZE_BYTES' => '16384', 'ENGINE' => $this->tables[$n]['engine']];
        }
        return $out;
    }

    private function isStatistics(array $params): array
    {
        [$schema, $only] = [$params[0] ?? null, $params[1] ?? null];
        if ($schema !== $this->database) {
            return [];
        }
        $names = array_keys($this->tables);
        usort($names, 'strcmp');
        $out = [];
        foreach ($names as $n) {
            $n = (string) $n;
            if ($only !== null && $n !== $only) {
                continue;
            }
            $idx = $this->tables[$n]['indexes'];
            $inames = array_keys($idx);
            usort($inames, static function ($a, $b): int {
                $pa = $a === 'PRIMARY' ? 0 : 1;
                $pb = $b === 'PRIMARY' ? 0 : 1;
                return $pa !== $pb ? $pa - $pb : strcmp((string) $a, (string) $b);
            });
            foreach ($inames as $iname) {
                if (!$idx[$iname]['unique']) {
                    continue;
                }
                foreach ($idx[$iname]['columns'] as $col) {
                    $c = $this->tables[$n]['columns'][$col];
                    $out[] = ['TABLE_NAME' => $n, 'INDEX_NAME' => (string) $iname, 'COLUMN_NAME' => $col,
                        'DATA_TYPE' => $c['type'], 'NUMERIC_SCALE' => $c['scale'] === null ? null : (string) $c['scale'],
                        'IS_NULLABLE' => $c['nullable'] && $iname !== 'PRIMARY' ? 'YES' : 'NO'];
                }
            }
        }
        return $out;
    }

    private function isColumns(string $sql, array $params): array
    {
        [$schema, $only] = [$params[0] ?? null, $params[1] ?? null];
        if ($schema !== $this->database) {
            return [];
        }
        $types = null;
        if (preg_match("/DATA_TYPE IN \\(([^)]*)\\)/", $sql, $m) === 1) {
            $types = array_map(static function (string $t): string {
                return trim($t, " '");
            }, explode(',', $m[1]));
        }
        $names = array_keys($this->tables);
        usort($names, 'strcmp');
        $out = [];
        foreach ($names as $n) {
            $n = (string) $n;
            if ($only !== null && $n !== $only) {
                continue;
            }
            foreach ($this->tables[$n]['columns'] as $cname => $c) {
                if ($types !== null && !in_array($c['type'], $types, true)) {
                    continue;
                }
                $out[] = ['TABLE_NAME' => $n, 'COLUMN_NAME' => (string) $cname, 'DATA_TYPE' => $c['type'],
                    'CHARSET' => $c['charset'] ?? '', 'EXTRA' => $c['extra'],
                    'MAX_CHARS' => $c['maxChars'] === null ? null : (string) $c['maxChars'],
                    'MAX_BYTES' => $c['maxBytes'] === null ? null : (string) $c['maxBytes']];
            }
        }
        return $out;
    }

    private function table(string $name): array
    {
        if (!isset($this->tables[$name])) {
            throw new DbException("Table '{$this->database}.$name' doesn't exist", 1146);
        }
        return $this->tables[$name];
    }

    private function runSelect(FakeSql $q, array $params): array
    {
        $q->expectWord('SELECT');
        $items = [];
        do {
            if ($q->peekWord('COUNT')) {
                $q->expectWord('COUNT');
                $q->expect('(');
                $q->expect('*');
                $q->expect(')');
                $q->expectWord('AS');
                $items[] = ['count', $q->word()];
            } elseif ($q->peekWord('SHA2')) {
                $col = $this->sha2($q);
                $q->expectWord('AS');
                $items[] = ['sha', $col, $q->word()];
            } elseif ($q->peekWord('MIN')) {
                $q->expectWord('MIN');
                $q->expect('(');
                $col = $q->convertBinary();
                $q->expect(')');
                $q->expectWord('AS');
                $items[] = ['min', $col, $q->word()];
            } elseif ($q->peekWord('CONVERT')) {
                $col = $q->convertBinary();
                $q->expectWord('AS');
                $items[] = ['binary', $col, $q->ident()];
            } else {
                $col     = $q->ident();
                $items[] = ['col', $col, $col];
            }
        } while ($q->accept(','));
        $q->expectWord('FROM');
        $tname = $q->ident();
        $t     = $this->table($tname);
        foreach ($items as $it) {
            if ($it[0] !== 'count' && !array_key_exists($it[1], $t['columns'])) {
                throw new DbException("Unknown column '{$it[1]}' in 'field list'", 1054);
            }
        }
        $pi    = 0;
        $where = null;
        if ($q->acceptWord('WHERE')) {
            $where = $this->parseCondition($q, $t, $params, $pi);
        }
        $group = null;
        if ($q->acceptWord('GROUP')) {
            $q->expectWord('BY');
            $group = $q->word();
        }
        $order = [];
        $limit = null;
        if ($q->acceptWord('ORDER')) {
            $q->expectWord('BY');
            do {
                $order[] = $q->peekIdent() ? $q->ident() : $q->word();
            } while ($q->accept(','));
        }
        if ($q->acceptWord('LIMIT')) {
            $limit = (int) $q->number();
        }
        $q->end();
        if ($pi !== count($params)) {
            throw new \LogicException('Parameters left unbound: ' . count($params) . ' given, ' . $pi . ' used.');
        }

        $rows = [];
        foreach ($t['rows'] as $row) {
            if ($where === null || $where($row)) {
                $rows[] = $row;
            }
        }
        if ($group !== null) {
            return $this->grouped($items, $group, $order, $limit, $rows);
        }
        if ($order !== []) {
            usort($rows, function (array $a, array $b) use ($order, $t): int {
                foreach ($order as $col) {
                    $c = $this->compare($t, $col, $a[$col], $b[$col], false);
                    if ($c !== 0) {
                        return $c;
                    }
                }
                return 0;
            });
        }
        if ($limit !== null) {
            $rows = array_slice($rows, 0, $limit);
        }
        if (count($items) === 1 && $items[0][0] === 'count') {
            return [[$items[0][1] => (string) count($rows)]];
        }
        $out = [];
        foreach ($rows as $row) {
            $o = [];
            foreach ($items as $it) {
                $v = $row[$it[1]];
                if ($it[0] === 'col' && $v !== null && ($t['columns'][$it[1]]['charset'] ?? '') === 'latin1') {
                    $v = self::latin1ToUtf8($v);
                }
                $o[$it[2]] = $v;
            }
            $out[] = $o;
        }
        return $out;
    }

    /** WHERE: terms joined by AND; a term is a keyset comparison or a group of LIKEs joined by OR. */
    private function parseCondition(FakeSql $q, array $t, array $params, int &$pi): callable
    {
        $terms = [];
        do {
            $terms[] = $this->parseTerm($q, $t, $params, $pi);
        } while ($q->acceptWord('AND'));
        return static function (array $row) use ($terms): bool {
            foreach ($terms as $f) {
                if (!$f($row)) {
                    return false;
                }
            }
            return true;
        };
    }

    private function parseTerm(FakeSql $q, array $t, array $params, int &$pi): callable
    {
        if ($q->peekWord('SHA2')) {
            // SHA2(CONVERT(`col` USING binary), 256) > ?
            $col = $this->sha2($q);
            $op  = $q->op();
            $q->expect('?');
            if (!array_key_exists($pi, $params)) {
                throw new \LogicException('Not enough parameters');
            }
            $p = (string) $params[$pi++];
            return static function (array $row) use ($col, $op, $p): bool {
                if ($row[$col] === null) {
                    return false;
                }
                $c = strcmp(hash('sha256', $row[$col]), $p);
                return $op === '>' ? $c > 0 : ($op === '>=' ? $c >= 0 : ($op === '<' ? $c < 0 : $c === 0));
            };
        }
        if ($q->peekWord('CONVERT')) {
            return $this->parseLike($q, $t, $params, $pi);
        }
        $q->expect('(');
        if ($q->peekIdent()) {
            // (k1, k2) > (p1, p2)
            $cols = [];
            do {
                $cols[] = $q->ident();
            } while ($q->accept(','));
            $q->expect(')');
            $op = $q->op();
            $q->expect('(');
            $vals = [];
            do {
                $vals[] = $this->parseParam($q, $params, $pi);
            } while ($q->accept(','));
            $q->expect(')');
            if (count($cols) !== count($vals)) {
                throw new DbException('Operand should contain ' . count($cols) . ' column(s)', 1241);
            }
            return function (array $row) use ($cols, $vals, $op, $t): bool {
                $c = 0;
                foreach ($cols as $i => $col) {
                    $c = $this->compare($t, $col, $row[$col], $vals[$i][0], $vals[$i][1]);
                    if ($c !== 0) {
                        break;
                    }
                }
                switch ($op) {
                    case '>':
                        return $c > 0;
                    case '>=':
                        return $c >= 0;
                    case '<':
                        return $c < 0;
                    case '=':
                        return $c === 0;
                }
                throw new \LogicException('Operator ' . $op);
            };
        }
        // ( like OR like ... )
        $likes = [];
        do {
            $likes[] = $this->parseLike($q, $t, $params, $pi);
        } while ($q->acceptWord('OR'));
        $q->expect(')');
        return static function (array $row) use ($likes): bool {
            foreach ($likes as $f) {
                if ($f($row)) {
                    return true;
                }
            }
            return false;
        };
    }

    private function parseLike(FakeSql $q, array $t, array $params, int &$pi): callable
    {
        $col = $q->convertBinary();
        if (!array_key_exists($col, $t['columns'])) {
            throw new DbException("Unknown column '$col' in 'where clause'", 1054);
        }
        $q->expectWord('LIKE');
        $q->expect('?');
        if (!array_key_exists($pi, $params)) {
            throw new \LogicException('Not enough parameters');
        }
        $pattern = (string) $params[$pi++];
        $escape  = '\\';
        if ($q->acceptWord('ESCAPE')) {
            $escape = $q->string();
        }
        $regex = self::likeRegex($pattern, $escape);
        return static function (array $row) use ($col, $regex): bool {
            $v = $row[$col];
            return $v !== null && preg_match($regex, $v) === 1;
        };
    }

    /** SHA2(CONVERT(`col` USING binary), 256): the column's name. */
    private function sha2(FakeSql $q): string
    {
        $q->expectWord('SHA2');
        $q->expect('(');
        $col = $q->convertBinary();
        $q->expect(',');
        $q->number();
        $q->expect(')');
        return $col;
    }

    /**
     * SELECT SHA2(…) AS h, COUNT(*) AS n, MIN(…) AS v … GROUP BY h ORDER BY h:
     * the groups of equal values, by their SHA-256 (NULL never in a group).
     */
    private function grouped(array $items, string $group, array $order, ?int $limit, array $rows): array
    {
        $by = null;
        foreach ($items as $it) {
            if ($it[0] === 'sha' && $it[2] === $group) {
                $by = $it[1];
            }
        }
        if ($by === null || ($order !== [] && $order !== [$group])) {
            throw new DbException("Unknown column '$group' in 'group statement'", 1054);
        }
        $groups = [];
        foreach ($rows as $row) {
            if ($row[$by] !== null) {
                $groups[hash('sha256', $row[$by])][] = $row;
            }
        }
        ksort($groups, SORT_STRING);
        if ($limit !== null) {
            $groups = array_slice($groups, 0, $limit, true);
        }
        $out = [];
        foreach ($groups as $h => $members) {
            $o = [];
            foreach ($items as $it) {
                if ($it[0] === 'sha') {
                    $o[$it[2]] = (string) $h;
                } elseif ($it[0] === 'count') {
                    $o[$it[1]] = (string) count($members);
                } elseif ($it[0] === 'min') {
                    $values = array_column($members, $it[1]);
                    sort($values, SORT_STRING);
                    $o[$it[2]] = $values[0];
                } else {
                    $o[$it[2]] = $members[0][$it[1]];
                }
            }
            $out[] = $o;
        }
        return $out;
    }

    /** UNHEX(?): the parameter's bytes (null for a string that is not hex, as MySQL). */
    private static function unhex(FakeSql $q, array $params, int &$pi): ?string
    {
        $q->expectWord('UNHEX');
        $q->expect('(');
        $q->expect('?');
        $q->expect(')');
        if (!array_key_exists($pi, $params)) {
            throw new \LogicException('Not enough parameters');
        }
        $v = $params[$pi++];
        if ($v === null || !ctype_xdigit((string) $v) || strlen((string) $v) % 2 !== 0) {
            return $v === '' ? '' : null;
        }
        return (string) hex2bin((string) $v);
    }

    /** @return array{0: ?string, 1: bool} the value, and whether it was CAST to an exact number */
    private function parseParam(FakeSql $q, array $params, int &$pi): array
    {
        $exact = false;
        if ($q->acceptWord('CAST')) {
            $q->expect('(');
            $q->expect('?');
            $q->expectWord('AS');
            $q->expectWord('DECIMAL');
            $q->expect('(');
            $q->number();
            $q->expect(',');
            $q->number();
            $q->expect(')');
            $q->expect(')');
            $exact = true;
        } else {
            $q->expect('?');
        }
        if (!array_key_exists($pi, $params)) {
            throw new \LogicException('Not enough parameters');
        }
        $v = $params[$pi++];
        return [$v === null ? null : (string) $v, $exact];
    }

    private function runUpdate(FakeSql $q, array $params): int
    {
        $q->expectWord('UPDATE');
        $tname = $q->ident();
        $t     = $this->table($tname);
        $q->expectWord('SET');
        $pi  = 0;
        $set = [];
        do {
            $col = $q->ident();
            if (!array_key_exists($col, $t['columns'])) {
                throw new DbException("Unknown column '$col' in 'field list'", 1054);
            }
            $q->expect('=');
            if ($q->acceptWord('CASE')) {
                // CASE CONVERT(`col` USING binary) WHEN UNHEX(?) THEN ? | UNHEX(?) … END
                $on  = $q->convertBinary();
                $map = [];
                while ($q->peekWord('WHEN')) {
                    $q->expectWord('WHEN');
                    $old = self::unhex($q, $params, $pi);
                    $q->expectWord('THEN');
                    if ($q->peekWord('UNHEX')) {
                        $map[(string) $old] = [self::unhex($q, $params, $pi), true];
                    } else {
                        $q->expect('?');
                        $v                   = $params[$pi++] ?? null;
                        $map[(string) $old] = [$v === null ? null : (string) $v, false];
                    }
                }
                $q->expectWord('END');
                $set[$col] = ['case', $on, $map];
                continue;
            }
            $hex = false;
            if ($q->acceptWord('UNHEX')) {
                $q->expect('(');
                $q->expect('?');
                $q->expect(')');
                $hex = true;
            } else {
                $q->expect('?');
            }
            $v = $params[$pi++] ?? null;
            if ($hex && $v !== null) {
                if (!ctype_xdigit((string) $v) || strlen((string) $v) % 2 !== 0) {
                    $v = null; // MySQL: UNHEX of a non-hex string is NULL
                } else {
                    $v = (string) hex2bin((string) $v);
                }
            }
            $set[$col] = ['value', $v === null ? null : (string) $v, $hex];
        } while ($q->accept(','));
        $q->expectWord('WHERE');
        $conds = [];
        do {
            if ($q->peekWord('CONVERT')) {
                $col = $q->convertBinary();
                $q->expectWord('IN');
                $q->expect('(');
                $in = [];
                do {
                    $in[(string) self::unhex($q, $params, $pi)] = true;
                } while ($q->accept(','));
                $q->expect(')');
                $conds[] = ['in', $col, $in];
                continue;
            }
            $col = $q->ident();
            $q->expect('=');
            $conds[] = ['eq', $col, $this->parseParam($q, $params, $pi)];
        } while ($q->acceptWord('AND'));
        $q->end();
        if ($pi !== count($params)) {
            throw new \LogicException('Parameters left unbound in UPDATE');
        }
        // MySQL refuses to update a generated column.
        foreach ($set as $col => $unused) {
            $extra = strtoupper($t['columns'][$col]['extra']);
            if (strpos($extra, 'GENERATED') !== false || in_array($extra, ['VIRTUAL', 'PERSISTENT', 'STORED'], true)) {
                throw new DbException("The value specified for generated column '$col' in table '$tname' is not allowed.", 3105);
            }
        }
        $n = 0;
        foreach ($this->tables[$tname]['rows'] as $i => $row) {
            $match = true;
            foreach ($conds as [$kind, $col, $val]) {
                if ($kind === 'in') {
                    if ($row[$col] === null || !isset($val[$row[$col]])) {
                        $match = false;
                        break;
                    }
                    continue;
                }
                if ($this->compare($t, $col, $row[$col], $val[0], $val[1]) !== 0 || $row[$col] === null) {
                    $match = false;
                    break;
                }
            }
            if (!$match) {
                continue;
            }
            $changed = false;
            foreach ($set as $col => $how) {
                if ($how[0] === 'case') {
                    // A row matching no WHEN gets NULL, as in MySQL (none does here: WHERE … IN).
                    [$v, $hex] = $how[2][(string) $row[$how[1]]] ?? [null, false];
                } else {
                    [, $v, $hex] = $how;
                }
                $stored = $this->store($tname, $col, $v, $hex);
                if ($stored !== $row[$col]) {
                    $changed = true;
                }
                $this->tables[$tname]['rows'][$i][$col] = $stored;
            }
            if ($changed) {
                $n++;
            }
        }
        return $n;
    }

    /** A value as the column stores it: converted to its charset, checked against its length. */
    private function store(string $table, string $col, ?string $v, bool $raw): ?string
    {
        if ($v === null) {
            return null;
        }
        $c = $this->tables[$table]['columns'][$col];
        if ($c['charset'] === 'latin1' && !$raw) {
            if (preg_match('//u', $v) !== 1) {
                if ($this->strict) {
                    throw new DbException("Incorrect string value for column '$col'", 1366);
                }
            }
            $v = self::utf8ToLatin1($v, $this->strict, $col);
        } elseif (in_array($c['charset'], ['utf8mb4', 'utf8', 'utf8mb3'], true)) {
            if (preg_match('//u', $v) !== 1) {
                if ($this->strict) {
                    throw new DbException("Incorrect string value: '" . bin2hex(substr($v, 0, 8)) . "' for column '$col'", 1366);
                }
                $v = (string) preg_replace('/[\x80-\xFF]/', '?', $v);
            }
        }
        if ($c['type'] === 'json' && json_decode($v) === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new DbException("Invalid JSON text: column '$col'", 3140);
        }
        // Length: characters for (var)char/(var)binary, bytes for text and blob.
        $fixed = in_array($c['type'], ['char', 'varchar', 'binary', 'varbinary'], true);
        if ($fixed && $c['maxChars'] !== null) {
            $isUtf8 = in_array($c['charset'], ['utf8mb4', 'utf8', 'utf8mb3'], true);
            $len    = $isUtf8 ? strlen($v) - (int) preg_match_all('/[\x80-\xBF]/', $v) : strlen($v);
            if ($len > (int) $c['maxChars']) {
                if ($this->strict) {
                    throw new DbException("Data too long for column '$col' at row 1", 1406);
                }
                $this->truncations[] = "$table.$col";
                $v = $isUtf8 ? self::utf8Prefix($v, (int) $c['maxChars']) : substr($v, 0, (int) $c['maxChars']);
            }
        } elseif ($c['maxBytes'] !== null && strlen($v) > (int) $c['maxBytes']) {
            if ($this->strict) {
                throw new DbException("Data too long for column '$col' at row 1", 1406);
            }
            $this->truncations[] = "$table.$col";
            $v = substr($v, 0, (int) $c['maxBytes']);
        }
        return $v;
    }

    /**
     * Compare a stored value with another (stored or a parameter): integers
     * exactly, or as doubles when $exact is false and the column is an
     * integer one compared with a string parameter (MySQL's conversion).
     */
    private function compare(array $t, string $col, ?string $a, ?string $b, bool $exact): int
    {
        if ($a === null || $b === null) {
            return $a === $b ? 0 : ($a === null ? -1 : 1);
        }
        $c = $t['columns'][$col];
        if (in_array($c['type'], self::INTEGER_TYPES, true) || in_array($c['type'], ['decimal', 'numeric'], true)) {
            if ($exact || !is_numeric($b)) {
                return self::compareNumeric($a, $b);
            }
            // A string parameter against an integer column: both as DOUBLE.
            return (float) $a <=> (float) $b;
        }
        if ($t['collation'] === 'ci') {
            return strcmp(strtolower($a), strtolower($b)) <=> 0;
        }
        return strcmp($a, $b) <=> 0;
    }

    private static function compareNumeric(string $a, string $b): int
    {
        $a = trim($a);
        $b = trim($b);
        $na = $a !== '' && $a[0] === '-';
        $nb = $b !== '' && $b[0] === '-';
        if ($na !== $nb) {
            return $na ? -1 : 1;
        }
        $ia = ltrim(ltrim($a, '+-'), '0');
        $ib = ltrim(ltrim($b, '+-'), '0');
        [$ia, $fa] = array_pad(explode('.', $ia, 2), 2, '');
        [$ib, $fb] = array_pad(explode('.', $ib, 2), 2, '');
        $c = strlen($ia) <=> strlen($ib);
        if ($c === 0) {
            $c = strcmp($ia, $ib) <=> 0;
        }
        if ($c === 0) {
            $w = max(strlen($fa), strlen($fb));
            $c = strcmp(str_pad($fa, $w, '0'), str_pad($fb, $w, '0')) <=> 0;
        }
        return $na ? -$c : $c;
    }

    /** MySQL's LIKE as a byte regex: % any bytes, _ one byte, $escape the next character literal. */
    public static function likeRegex(string $pattern, string $escape): string
    {
        $out = '';
        $n   = strlen($pattern);
        for ($i = 0; $i < $n; $i++) {
            $ch = $pattern[$i];
            if ($escape !== '' && $ch === $escape && $i + 1 < $n) {
                $out .= preg_quote($pattern[++$i], '/');
            } elseif ($ch === '%') {
                $out .= '.*';
            } elseif ($ch === '_') {
                $out .= '.';
            } else {
                $out .= preg_quote($ch, '/');
            }
        }
        return '/^' . $out . '$/s';
    }

    public static function latin1ToUtf8(string $s): string
    {
        return (string) preg_replace_callback('/[\x80-\xFF]/', static function (array $m): string {
            $b = ord($m[0]);
            return chr(0xC0 | ($b >> 6)) . chr(0x80 | ($b & 0x3F));
        }, $s);
    }

    private static function utf8ToLatin1(string $s, bool $strict, string $col): string
    {
        $out = '';
        $n   = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $b = ord($s[$i]);
            if ($b < 0x80) {
                $out .= $s[$i];
                continue;
            }
            if (($b & 0xE0) === 0xC0 && $i + 1 < $n) {
                $cp = (($b & 0x1F) << 6) | (ord($s[$i + 1]) & 0x3F);
                $i++;
                if ($cp <= 0xFF) {
                    $out .= chr($cp);
                    continue;
                }
            } else {
                // 3 or 4 byte character: outside latin1
                $len = ($b & 0xF0) === 0xE0 ? 3 : (($b & 0xF8) === 0xF0 ? 4 : 1);
                $i  += $len - 1;
            }
            if ($strict) {
                throw new DbException("Incorrect string value for column '$col'", 1366);
            }
            $out .= '?';
        }
        return $out;
    }

    private static function utf8Prefix(string $s, int $chars): string
    {
        if (preg_match('/^.{0,' . $chars . '}/su', $s, $m) === 1) {
            return $m[0];
        }
        return substr($s, 0, $chars);
    }
}

/** A small tokenizer for the engine's SQL. */
final class FakeSql
{
    /** @var array<int, array{0: string, 1: string}> */
    private $t = [];

    /** @var int */
    private $i = 0;

    /** @var string */
    private $sql;

    public function __construct(string $sql)
    {
        $this->sql = $sql;
        $n = strlen($sql);
        $i = 0;
        while ($i < $n) {
            $ch = $sql[$i];
            if (ctype_space($ch)) {
                $i++;
                continue;
            }
            if ($ch === '`') {
                $j = $i + 1;
                $v = '';
                while (true) {
                    if ($j >= $n) {
                        throw new DbException('You have an error in your SQL syntax (unclosed identifier)', 1064);
                    }
                    if ($sql[$j] === '`') {
                        if ($j + 1 < $n && $sql[$j + 1] === '`') {
                            $v .= '`';
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $v .= $sql[$j++];
                }
                $this->t[] = ['ident', $v];
                $i = $j + 1;
                continue;
            }
            if ($ch === "'") {
                $j = $i + 1;
                $v = '';
                while (true) {
                    if ($j >= $n) {
                        throw new DbException('You have an error in your SQL syntax (unclosed string)', 1064);
                    }
                    if ($sql[$j] === '\\' && $j + 1 < $n) {
                        $v .= $sql[$j + 1];
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === "'") {
                        if ($j + 1 < $n && $sql[$j + 1] === "'") {
                            $v .= "'";
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $v .= $sql[$j++];
                }
                $this->t[] = ['string', $v];
                $i = $j + 1;
                continue;
            }
            if (ctype_digit($ch)) {
                $j = $i;
                while ($j < $n && ctype_digit($sql[$j])) {
                    $j++;
                }
                $this->t[] = ['number', substr($sql, $i, $j - $i)];
                $i = $j;
                continue;
            }
            if (ctype_alpha($ch) || $ch === '_') {
                $j = $i;
                while ($j < $n && (ctype_alnum($sql[$j]) || $sql[$j] === '_')) {
                    $j++;
                }
                $this->t[] = ['word', substr($sql, $i, $j - $i)];
                $i = $j;
                continue;
            }
            if (($ch === '>' || $ch === '<') && $i + 1 < $n && $sql[$i + 1] === '=') {
                $this->t[] = ['op', $ch . '='];
                $i += 2;
                continue;
            }
            if (strpos('(),=*?><', $ch) !== false) {
                $this->t[] = [$ch === '>' || $ch === '<' ? 'op' : 'punct', $ch];
                if ($ch === '=') {
                    $this->t[count($this->t) - 1] = ['punct', '='];
                }
                $i++;
                continue;
            }
            throw new DbException('You have an error in your SQL syntax near « ' . substr($sql, $i, 20) . ' »', 1064);
        }
    }

    private function fail(string $what): void
    {
        $near = $this->t[$this->i][1] ?? '(end)';
        throw new DbException("You have an error in your SQL syntax: expected $what near « $near » in: " . $this->sql, 1064);
    }

    public function peekWord(string $w): bool
    {
        $tok = $this->t[$this->i] ?? null;
        return $tok !== null && $tok[0] === 'word' && strcasecmp($tok[1], $w) === 0;
    }

    public function peekIdent(): bool
    {
        $tok = $this->t[$this->i] ?? null;
        return $tok !== null && $tok[0] === 'ident';
    }

    public function acceptWord(string $w): bool
    {
        if ($this->peekWord($w)) {
            $this->i++;
            return true;
        }
        return false;
    }

    public function expectWord(string $w): void
    {
        if (!$this->acceptWord($w)) {
            $this->fail($w);
        }
    }

    public function word(): string
    {
        $tok = $this->t[$this->i] ?? null;
        if ($tok === null || $tok[0] !== 'word') {
            $this->fail('a word');
        }
        $this->i++;
        return $tok[1];
    }

    public function ident(): string
    {
        $tok = $this->t[$this->i] ?? null;
        if ($tok === null || $tok[0] !== 'ident') {
            $this->fail('an identifier');
        }
        $this->i++;
        return $tok[1];
    }

    public function string(): string
    {
        $tok = $this->t[$this->i] ?? null;
        if ($tok === null || $tok[0] !== 'string') {
            $this->fail('a string');
        }
        $this->i++;
        return $tok[1];
    }

    public function number(): string
    {
        $tok = $this->t[$this->i] ?? null;
        if ($tok === null || $tok[0] !== 'number') {
            $this->fail('a number');
        }
        $this->i++;
        return $tok[1];
    }

    public function op(): string
    {
        $tok = $this->t[$this->i] ?? null;
        if ($tok === null || ($tok[0] !== 'op' && !($tok[0] === 'punct' && $tok[1] === '='))) {
            $this->fail('an operator');
        }
        $this->i++;
        return $tok[1];
    }

    public function accept(string $p): bool
    {
        $tok = $this->t[$this->i] ?? null;
        if ($tok !== null && $tok[0] === 'punct' && $tok[1] === $p) {
            $this->i++;
            return true;
        }
        return false;
    }

    public function expect(string $p): void
    {
        if (!$this->accept($p)) {
            $this->fail("« $p »");
        }
    }

    /** CONVERT(`col` USING binary): the column's name. */
    public function convertBinary(): string
    {
        $this->expectWord('CONVERT');
        $this->expect('(');
        $col = $this->ident();
        $this->expectWord('USING');
        $this->expectWord('binary');
        $this->expect(')');
        return $col;
    }

    public function end(): void
    {
        if ($this->i !== count($this->t)) {
            $this->fail('the end of the statement');
        }
    }
}
