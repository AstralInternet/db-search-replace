<?php

declare(strict_types=1);

/**
 * DB Search & Replace — a database's health, before and after a real run.
 *
 *   SRDB_PASS=… php tests/integrity.php HOST PORT USER DATABASE [SEARCH]
 *
 * Reads every text column of every keyed table and counts, as JSON:
 *   serialized       values that look serialized (WordPress's strict rules)
 *   serializedBad    …of those, the ones unserialize() cannot read (no class loaded)
 *   json             values that look like a JSON object or list
 *   jsonBad          …of those, the ones that do not decode
 *   search           values holding SEARCH as bytes (when given)
 * A run must never add to serializedBad or jsonBad: compare the two outputs.
 * Nothing is written. A list of the bad values' places (table.column key) is
 * printed with --list, to compare them too.
 */

namespace Astral360\SearchReplace;

require __DIR__ . '/../lib/autoload.php';

$args = \array_values(\array_filter(\array_slice($argv, 1), static function (string $a): bool {
    return $a !== '--list';
}));
$list = \in_array('--list', $argv, true);
if (\count($args) < 4) {
    \fwrite(\STDERR, "Usage: php tests/integrity.php HOST PORT USER DATABASE [SEARCH] [--list]\n");
    exit(1);
}
[$host, $port, $user, $name] = $args;
$search = $args[4] ?? '';

$db     = Database::connect(['host' => $host, 'port' => (int) $port, 'user' => $user, 'pass' => (string) \getenv('SRDB_PASS'), 'name' => $name]);
$schema = new Database($db);
$out    = ['serialized' => 0, 'serializedBad' => 0, 'json' => 0, 'jsonBad' => 0, 'search' => 0];
$bad    = [];

foreach ($schema->tables() as $t) {
    if ($t['pk'] === [] || $t['columns'] === []) {
        continue;
    }
    $pk   = \implode(', ', \array_map([Database::class, 'quote'], $t['pk']));
    $cols = [];
    foreach ($t['columns'] as $c) {
        $cols[] = $c['mode'] === 'bytes' ? 'CONVERT(' . Database::quote($c['name']) . ' USING binary) AS ' . Database::quote($c['name']) : Database::quote($c['name']);
    }
    $last = null;
    while (true) {
        $sql = 'SELECT ' . $pk . ', ' . \implode(', ', $cols) . ' FROM ' . Database::quote($t['name'])
            . ($last !== null ? ' WHERE (' . $pk . ') > (' . \implode(', ', $t['keyParams']) . ')' : '')
            . ' ORDER BY ' . $pk . ' LIMIT 2000';
        $rows = $db->select($sql, $last ?? []);
        if ($rows === []) {
            break;
        }
        foreach ($rows as $row) {
            foreach ($t['columns'] as $c) {
                $v = $row[$c['name']] ?? null;
                if (!\is_string($v) || $v === '') {
                    continue;
                }
                if ($search !== '' && \strpos($v, $search) !== false) {
                    $out['search']++;
                }
                $where = $t['name'] . '.' . $c['name'] . ' ' . \implode(',', \array_map(static function (string $p) use ($row): string {
                    return (string) $row[$p];
                }, $t['pk']));
                if (SerializedValue::looks($v)) {
                    $out['serialized']++;
                    if (!SerializedValue::readsBack(\trim($v))) {
                        $out['serializedBad']++;
                        $bad[] = 'S ' . $where;
                    }
                } elseif (JsonValue::looks($v) && (\trim($v)[0] === '{' || \preg_match('/^\[\s*[\[{"\d-]/', \trim($v)) === 1)) {
                    $out['json']++;
                    \json_decode($v);
                    if (\json_last_error() !== \JSON_ERROR_NONE) {
                        $out['jsonBad']++;
                        $bad[] = 'J ' . $where;
                    }
                }
            }
        }
        $lastRow = $rows[\count($rows) - 1];
        $last    = \array_map(static function (string $p) use ($lastRow): string {
            return (string) $lastRow[$p];
        }, $t['pk']);
        if (\count($rows) < 2000) {
            break;
        }
    }
}
$db->close();
echo \json_encode($out), "\n";
if ($list) {
    \sort($bad);
    echo \implode("\n", $bad), "\n";
}
