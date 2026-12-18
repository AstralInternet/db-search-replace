<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * End-to-end tests without MySQL: Database and SearchReplace (and Cli::work)
 * over FakeConnector (tests/fake_connector.php), an in-memory stand-in that
 * understands the SQL the engine sends: paging, cursors, the SQL filter, dry
 * run, transactions, strict mode, latin1 columns, failures.
 *
 *   php tests/e2e.php
 */

namespace Astral360\SearchReplace;

use Astral360\SearchReplace\Testing\FakeConnector;

if (\PHP_SAPI !== 'cli') {
    exit;
}

$root = \dirname(__DIR__);
require $root . '/lib/autoload.php';
require __DIR__ . '/fake_connector.php';

\error_reporting(-1);
\set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if ((\error_reporting() & $no) === 0) {
        return false; // silenced with @
    }
    throw new \ErrorException($str, 0, $no, $file, $line);
});

$fails = 0;
$count = 0;
$only  = $argv[1] ?? '';
function check(string $label, bool $ok, string $detail = ''): void
{
    global $fails, $count;
    $count++;
    if ($ok) {
        echo "  ok   $label\n";
        return;
    }
    $fails++;
    echo "  FAIL $label" . ($detail !== '' ? "\n       " . $detail : '') . "\n";
}

/** Run $fn; a Throwable becomes a failed check instead of stopping the suite. */
function group(string $name, callable $fn): void
{
    global $only;
    if ($only !== '' && \stripos($name, $only) === false) {
        return;
    }
    echo $name . "\n";
    try {
        $fn();
    } catch (\Throwable $e) {
        check('(no exception)', false, \get_class($e) . ': ' . $e->getMessage() . ' @ ' . \basename($e->getFile()) . ':' . $e->getLine());
    }
}

function throwsE(callable $fn): string
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return \get_class($e) . ': ' . $e->getMessage();
    }
    return '';
}

function j($v): string
{
    return (string) \json_encode($v, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
}

// ---------------------------------------------------------------------------- fixtures

const BIG = ['type' => 'bigint', 'nullable' => false];
const INT = ['type' => 'int', 'nullable' => false];

function wpOptionsRows(): array
{
    return [
        ['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => 'https://old.com'],
        ['option_id' => '2', 'option_name' => 'home', 'option_value' => 'http://www.old.com'],
        ['option_id' => '3', 'option_name' => 'widget', 'option_value' => \serialize(['title' => 'Visit https://old.com', 'n' => 3])],
        ['option_id' => '4', 'option_name' => 'theme_mods', 'option_value' => \serialize(['logo' => 'https://old.com/logo.png', 'nested' => \serialize(['u' => 'http://old.com/a'])])],
        ['option_id' => '5', 'option_name' => 'json_opt', 'option_value' => '{"u":"https:\/\/old.com\/x","id":12345678901234567890,"o":{}}'],
        ['option_id' => '6', 'option_name' => 'unrelated', 'option_value' => 'nothing here'],
        ['option_id' => '7', 'option_name' => 'broken', 'option_value' => 's:30:"https://old.com/only-sixteen";'],
        ['option_id' => '8', 'option_name' => 'keyed', 'option_value' => 'a:1:{s:15:"https://old.com";s:1:"x";}'],
        ['option_id' => '9', 'option_name' => 'blogname', 'option_value' => 'My Blog'],
        ['option_id' => '10', 'option_name' => 'email', 'option_value' => 'admin@old.com'],
        ['option_id' => '11', 'option_name' => 'cdn', 'option_value' => '//old.com/cdn'],
        ['option_id' => '12', 'option_name' => 'json_in_json', 'option_value' => '{"d":"{\"u\":\"https:\\\\\/\\\\\/old.com\"}"}'],
    ];
}

/** What a domain run old.com → new.com must leave in wp_options, by option_id. */
function wpOptionsExpected(): array
{
    return [
        '1'  => 'https://new.com',
        '2'  => 'https://www.new.com',
        '3'  => \serialize(['title' => 'Visit https://new.com', 'n' => 3]),
        '4'  => \serialize(['logo' => 'https://new.com/logo.png', 'nested' => \serialize(['u' => 'https://new.com/a'])]),
        '5'  => '{"u":"https:\/\/new.com\/x","id":12345678901234567890,"o":{}}',
        '6'  => 'nothing here',
        '7'  => 's:30:"https://old.com/only-sixteen";',
        '8'  => 'a:1:{s:15:"https://old.com";s:1:"x";}',
        '9'  => 'My Blog',
        '10' => 'admin@old.com',
        '11' => '//new.com/cdn',
        '12' => '{"d":"{\"u\":\"https:\\\\\/\\\\\/new.com\"}"}',
    ];
}

function fixture(): FakeConnector
{
    return new FakeConnector('wp', [
        'wp_options' => [
            'columns' => [
                'option_id'    => BIG,
                'option_name'  => ['type' => 'varchar', 'maxChars' => 191, 'nullable' => false],
                'option_value' => ['type' => 'longtext'],
            ],
            'indexes' => ['PRIMARY' => ['columns' => ['option_id']], 'option_name' => ['columns' => ['option_name']]],
            'rows'    => wpOptionsRows(),
        ],
        'wp_posts' => [
            'columns' => [
                'ID'           => BIG,
                'post_title'   => ['type' => 'text'],
                'post_content' => ['type' => 'longtext'],
                'guid'         => ['type' => 'varchar', 'maxChars' => 255],
            ],
            'indexes' => ['PRIMARY' => ['columns' => ['ID']]],
            'rows'    => [
                ['ID' => '1', 'post_title' => 'Hello', 'post_content' => 'Go to http://old.com/page', 'guid' => 'http://old.com/?p=1'],
                ['ID' => '2', 'post_title' => 'Title https://old.com', 'post_content' => 'nothing', 'guid' => 'http://old.com/?p=2'],
                ['ID' => '3', 'post_title' => 'plain', 'post_content' => 'plain', 'guid' => 'x'],
            ],
        ],
        'log_nokey' => [
            'columns' => ['msg' => ['type' => 'text']],
            'rows'    => [['msg' => 'http://old.com/1'], ['msg' => 'none'], ['msg' => 'https://old.com/2']],
        ],
        'ninja' => [
            'columns' => [
                'form_id'  => INT,
                'meta_key' => ['type' => 'varchar', 'maxChars' => 100, 'nullable' => false],
                'value'    => ['type' => 'text'],
            ],
            'indexes' => ['uniq' => ['columns' => ['form_id', 'meta_key']]],
            'rows'    => [
                ['form_id' => '1', 'meta_key' => 'a', 'value' => 'http://old.com/f1'],
                ['form_id' => '1', 'meta_key' => 'b', 'value' => 'none'],
                ['form_id' => '2', 'meta_key' => 'a', 'value' => 'http://old.com/f2'],
            ],
        ],
        'nullable_uniq' => [
            'columns' => [
                'code'  => ['type' => 'varchar', 'maxChars' => 10, 'nullable' => true],
                'value' => ['type' => 'text'],
            ],
            'indexes' => ['code' => ['columns' => ['code']]],
            'rows'    => [['code' => null, 'value' => 'http://old.com/n'], ['code' => 'x', 'value' => 'http://old.com/x']],
        ],
        'gen' => [
            'columns' => [
                'id'    => INT,
                'src'   => ['type' => 'text'],
                'shown' => ['type' => 'varchar', 'maxChars' => 200, 'extra' => 'VIRTUAL GENERATED'],
                'kept'  => ['type' => 'varchar', 'maxChars' => 200, 'extra' => 'STORED'],
            ],
            'indexes' => ['PRIMARY' => ['columns' => ['id']]],
            'rows'    => [['id' => '1', 'src' => 'http://old.com/s', 'shown' => 'http://old.com/s', 'kept' => 'http://old.com/s']],
        ],
        'textkey' => [
            'columns' => ['slug' => ['type' => 'varchar', 'maxChars' => 100, 'nullable' => false], 'body' => ['type' => 'text']],
            'indexes' => ['PRIMARY' => ['columns' => ['slug']]],
            'rows'    => [['slug' => 'http://old.com/k', 'body' => 'http://old.com/b']],
        ],
    ]);
}

/** @return array{0: Report, 1: ?array, 2: SearchReplace, 3: Database} */
function runOn(FakeConnector $db, Pairs $pairs, array $tables, array $options = [], ?array $cursor = null, float $budget = 0.0, ?Report $report = null): array
{
    $schema = new Database($db);
    $engine = new SearchReplace($schema, $pairs, $options);
    $report = $report ?? new Report(50);
    $next   = $engine->run($tables, $cursor, $budget, $report);
    return [$report, $next, $engine, $schema];
}

function domainPairs(array $extra = []): Pairs
{
    return Pairs::fromInput(['mode' => 'domain', 'domainFrom' => 'old.com', 'domainTo' => 'new.com'] + $extra);
}

function column(FakeConnector $db, string $table, string $key, string $col): array
{
    $out = [];
    foreach ($db->rows($table) as $r) {
        $out[(string) $r[$key]] = $r[$col];
    }
    return $out;
}

function updatesOf(FakeConnector $db): array
{
    return $db->statements('UPDATE');
}

// ---------------------------------------------------------------------------- Database over the fake

group('Database::describe (over a fake connection)', static function (): void {
    $db = fixture();
    $schema = new Database($db);
    check('the current database is read', $schema->name() === 'wp');
    $all = [];
    foreach ($schema->tables() as $t) {
        $all[$t['name']] = $t;
    }
    check('base tables, by name', \array_keys($all) === ['gen', 'log_nokey', 'ninja', 'nullable_uniq', 'textkey', 'wp_options', 'wp_posts'], j(\array_keys($all)));
    $o = $all['wp_options'];
    check('the primary key, its exact-number placeholder', $o['pk'] === ['option_id'] && $o['keyName'] === 'PRIMARY' && $o['keyParams'] === ['CAST(? AS DECIMAL(65,0))'], j($o));
    $cols = \array_column($o['columns'], null, 'name');
    check('a key column is never a column to rewrite', !isset($cols['option_id']) && isset($cols['option_value'], $cols['option_name']));
    check('varchar: a limit in characters; longtext: in bytes', $cols['option_name']['limit'] === 191 && $cols['option_name']['limitUnit'] === 'chars' && $cols['option_value']['limitUnit'] === 'bytes', j($cols));
    check('no key: pk []', $all['log_nokey']['pk'] === [] && $all['log_nokey']['keyName'] === '');
    check('a NOT NULL unique key stands in for the primary key', $all['ninja']['pk'] === ['form_id', 'meta_key'] && $all['ninja']['keyName'] === 'uniq', j($all['ninja']));
    check('a nullable unique key is never used', $all['nullable_uniq']['pk'] === [], j($all['nullable_uniq']['pk']));
    $g = \array_column($all['gen']['columns'], 'name');
    check('generated columns (MySQL « VIRTUAL GENERATED », MariaDB « STORED ») left out', $g === ['src'], j($g));
    check('a text key column is not rewritten', \array_column($all['textkey']['columns'], 'name') === ['body']);
    check('table(): one table; an unknown or invalid name is null', $schema->table('wp_posts') !== null && $schema->table('nope') === null && $schema->table('') === null && $schema->table(\str_repeat('x', 65)) === null && $schema->table("a\0b") === null);
});

// ---------------------------------------------------------------------------- the run

group('SearchReplace: dry run', static function (): void {
    $db = fixture();
    $before = $db->tables;
    [$r] = runOn($db, domainPairs(), ['wp_options', 'wp_posts']);
    check('a dry run sends no UPDATE and no transaction', updatesOf($db) === [] && $db->commits === 0, j(updatesOf($db)));
    check('  and changes nothing', $db->tables === $before);
    $s = $r->tableStats('wp_options');
    check('rows read = rows holding a search (the SQL filter), changed counted', $s !== null && $s['read'] === 9 && $s['changed'] === 7 && $s['unsafe'] === 2 && $s['done'], j($s));
    $a = $r->toArray();
    check('samples of what would change', \count($a['samples']->wp_options ?? []) === 7);
    $shapes = [];
    foreach ($a['unsafe'] as $u) {
        $shapes[$u['key']] = $u['shape'];
    }
    check('the values left are listed, with their key and why', ($shapes['option_id=7'] ?? '') === 'serialized-unreadable' && ($shapes['option_id=8'] ?? '') === 'serialized-key', j($a['unsafe']));
    check('the default is a dry run', (new SearchReplace(new Database(fixture()), domainPairs())) instanceof SearchReplace && (static function (): bool {
        $db = fixture();
        runOn($db, domainPairs(), ['wp_options'], ['pageSize' => 500]);
        return updatesOf($db) === [];
    })());
});

group('SearchReplace: real run', static function (): void {
    $db = fixture();
    [$r] = runOn($db, domainPairs(), ['wp_options', 'wp_posts'], ['dryRun' => false]);
    $db->close(); // what is not committed is rolled back, as MySQL does at disconnect
    $got = column($db, 'wp_options', 'option_id', 'option_value');
    $exp = wpOptionsExpected();
    foreach ($exp as $id => $value) {
        check("wp_options #$id as expected", ($got[$id] ?? null) === $value, j($got[$id] ?? null) . ' expected ' . j($value));
    }
    foreach ($got as $id => $v) {
        if (SerializedValue::looks((string) $v) && (string) $id !== '7') {
            $ok = @\unserialize((string) $v, ['allowed_classes' => false]) !== false;
            check("wp_options #$id reads back", $ok);
        }
    }
    check('committed', $db->commits >= 1 && $db->rollbacks === 0);
    $posts = $db->rows('wp_posts');
    check('wp_posts: content, title and guid rewritten', $posts[0]['post_content'] === 'Go to https://new.com/page' && $posts[1]['post_title'] === 'Title https://new.com' && $posts[0]['guid'] === 'https://new.com/?p=1' && $posts[0]['post_title'] === 'Hello', j($posts));
    $upd = updatesOf($db);
    $first = '';
    foreach ($upd as $u) {
        if (\strpos($u['sql'], '`wp_posts`') !== false) {
            $first = $u['sql'];
            break;
        }
    }
    check('only the columns that changed are written', $first === 'UPDATE `wp_posts` SET `post_content` = ?, `guid` = ? WHERE `ID` = CAST(? AS DECIMAL(65,0))', $first);
    $s = $r->totals();
    check('totals', $s['changed'] === 9 && $s['failed'] === 0, j($s));
    check('rows without a search were never read', $r->tableStats('wp_posts')['read'] === 2);
});

group('SearchReplace: columns included and excluded', static function (): void {
    $db = fixture();
    runOn($db, domainPairs(), ['wp_posts'], ['dryRun' => false, 'exclude' => 'wp_posts.guid']);
    $p = $db->rows('wp_posts');
    check('an excluded column (table.column) is left', $p[0]['guid'] === 'http://old.com/?p=1' && $p[0]['post_content'] === 'Go to https://new.com/page', j($p[0]));
    $sel = \implode("\n", \array_column($db->statements('SELECT'), 'sql'));
    check('  and never read', \strpos($sel, '`guid`') === false);
    $db = fixture();
    runOn($db, domainPairs(), ['wp_posts'], ['dryRun' => false, 'exclude' => ['GUID']]);
    check('an excluded column by its name alone, any case', $db->rows('wp_posts')[0]['guid'] === 'http://old.com/?p=1');
    $db = fixture();
    runOn($db, domainPairs(), ['wp_posts'], ['dryRun' => false, 'include' => 'post_title']);
    $p = $db->rows('wp_posts');
    check('include: only those columns', $p[1]['post_title'] === 'Title https://new.com' && $p[0]['post_content'] === 'Go to http://old.com/page' && $p[0]['guid'] === 'http://old.com/?p=1', j($p));
});

group('SearchReplace: pages, a non-idempotent pair, slices and the cursor', static function (): void {
    $grow = new Pairs([['old.com', 'old.com.au']]);
    foreach ([1, 2, 3, 500] as $size) {
        $db = fixture();
        [$r] = runOn($db, $grow, ['wp_options', 'wp_posts'], ['dryRun' => false, 'pageSize' => $size]);
        $vals = \array_merge(\array_column($db->rows('wp_options'), 'option_value'), \array_column($db->rows('wp_posts'), 'guid'));
        $twice = \array_filter($vals, static function ($v): bool {
            return \strpos((string) $v, 'old.com.au.au') !== false;
        });
        $left = \array_filter($vals, static function ($v): bool {
            return \preg_match('/old\.com(?!\.au)/', (string) $v) === 1;
        });
        // #7 (broken) and #8 (a key) are left; nothing else holds a bare old.com
        check("page size $size: each row changed once, none twice, none skipped", $twice === [] && \count($left) === 2, j(['twice' => $twice, 'left' => $left]));
        check("page size $size: rows read counted over every page", $r->tableStats('wp_options')['read'] === 10, j($r->tableStats('wp_options')));
    }

    // Slices: a budget that runs out after every page, as the page's AJAX steps.
    $db = fixture();
    $report = new Report(50);
    $cursor = null;
    $steps  = 0;
    do {
        [, $cursor] = runOn($db, $grow, ['wp_options', 'wp_posts'], ['dryRun' => false, 'pageSize' => 2], $cursor, 1e-9, $report);
        $steps++;
    } while ($cursor !== null && $steps < 100);
    $one = fixture();
    [$single] = runOn($one, $grow, ['wp_options', 'wp_posts'], ['dryRun' => false, 'pageSize' => 2]);
    check('slices: the same result as one call', $db->tables === $one->tables && $steps > 3, "steps $steps");
    check('slices: the same totals', $report->totals() === $single->totals(), j([$report->totals(), $single->totals()]));

    $db = fixture();
    [, $next] = runOn($db, domainPairs(), ['wp_options'], ['dryRun' => false, 'pageSize' => 3], null, 1e-9);
    check('a slice returns the place after its page', $next === ['table' => 0, 'key' => ['3']], j($next));
    $db = fixture();
    runOn($db, domainPairs(), ['wp_options'], ['dryRun' => false], ['table' => 0, 'key' => ['3']]);
    $got = column($db, 'wp_options', 'option_id', 'option_value');
    check('resumed after key 3: rows 1-3 untouched, the rest done', $got['1'] === 'https://old.com' && $got['3'] === wpOptionsRows()[2]['option_value'] && $got['4'] === wpOptionsExpected()['4'], j($got));
    $db = fixture();
    [, $next] = runOn($db, domainPairs(), ['wp_options', 'wp_posts'], ['pageSize' => 500], null, 1e-9);
    check('a slice that ends a table points to the next one', $next === ['table' => 1, 'key' => null], j($next));
    check('a cursor beyond the plan is refused', \strpos(throwsE(static function (): void {
        runOn(fixture(), domainPairs(), ['wp_options'], [], ['table' => 5, 'key' => null]);
    }), 'does not fit') !== false);
    check('a cursor of the wrong width is refused', throwsE(static function (): void {
        runOn(fixture(), domainPairs(), ['wp_options'], [], ['table' => 0, 'key' => ['1', '2']]);
    }) !== '');
    check('a cursor that is not an int is refused', throwsE(static function (): void {
        runOn(fixture(), domainPairs(), ['wp_options'], [], ['table' => '0', 'key' => null]);
    }) !== '');
});

group('SearchReplace: keys', static function (): void {
    $db = fixture();
    [$r] = runOn($db, new Pairs([['old.com', 'old.com.br']]), ['log_nokey', 'nullable_uniq'], ['dryRun' => false]);
    check('no key, a replacement holding its search: nothing written', updatesOf($db) === []);
    $s = $r->tableStats('log_nokey');
    check('  the rows holding a search are counted, listed once, and said', $s['skipped'] === 'no_primary_key' && $s['unsafe'] === 2 && \count(\array_filter($r->toArray()['warnings'], static function (string $w): bool {
        return \strpos($w, 'log_nokey') === 0;
    })) === 1, j($r->toArray()));
    check('a nullable unique key is no key', $r->tableStats('nullable_uniq')['skipped'] === 'no_primary_key' && $db->rows('nullable_uniq')[1]['value'] === 'http://old.com/x');
    $db = fixture();
    runOn($db, domainPairs(), ['log_nokey', 'nullable_uniq'], ['dryRun' => false]);
    check('no key, the Domain mode: rewritten value by value', \array_column($db->rows('log_nokey'), 'msg') === ['https://new.com/1', 'none', 'https://new.com/2']
        && \array_column($db->rows('nullable_uniq'), 'value') === ['https://new.com/n', 'https://new.com/x'], j([$db->rows('log_nokey'), $db->rows('nullable_uniq')]));
    $db = fixture();
    runOn($db, domainPairs(), ['ninja'], ['dryRun' => false, 'pageSize' => 1]);
    $v = \array_column($db->rows('ninja'), 'value');
    check('a NOT NULL unique key of two columns: each row by its own key', $v === ['https://new.com/f1', 'none', 'https://new.com/f2'], j($v));
    $db = fixture();
    runOn($db, domainPairs(), ['gen', 'textkey'], ['dryRun' => false]);
    $g = $db->rows('gen')[0];
    check('a generated column is never written', $g['src'] === 'https://new.com/s' && $g['shown'] === 'http://old.com/s' && $g['kept'] === 'http://old.com/s', j($g));
    $t = $db->rows('textkey')[0];
    check('a key column is never written (the row stays where it is)', $t['slug'] === 'http://old.com/k' && $t['body'] === 'https://new.com/b', j($t));

    // Big integer keys: compared as exact numbers, never as doubles.
    $db = new FakeConnector('wp', ['big' => [
        'columns' => ['id' => ['type' => 'bigint', 'nullable' => false], 'v' => ['type' => 'text']],
        'indexes' => ['PRIMARY' => ['columns' => ['id']]],
        'rows'    => [['id' => '9007199254740992', 'v' => 'http://old.com/a'], ['id' => '9007199254740993', 'v' => 'http://old.com/b']],
    ]]);
    runOn($db, domainPairs(), ['big'], ['dryRun' => false, 'pageSize' => 1]);
    $v = column($db, 'big', 'id', 'v');
    check('big integer keys (2^53, 2^53+1): each row gets its own value', $v === ['9007199254740992' => 'https://new.com/a', '9007199254740993' => 'https://new.com/b'], j($v));

    // A composite key paged one row at a time, keys in a case-insensitive collation.
    $rows = [];
    foreach ([[2, 'b'], [1, 'B'], [1, 'a'], [2, 'A'], [1, 'c']] as [$pid, $k]) {
        $rows[] = ['post_id' => (string) $pid, 'meta_key' => $k . '_' . $pid, 'meta_value' => 'old.com'];
    }
    $db = new FakeConnector('wp', ['meta' => [
        'columns'   => ['post_id' => INT, 'meta_key' => ['type' => 'varchar', 'maxChars' => 191, 'nullable' => false], 'meta_value' => ['type' => 'longtext']],
        'indexes'   => ['PRIMARY' => ['columns' => ['post_id', 'meta_key']]],
        'rows'      => $rows,
        'collation' => 'ci',
    ]]);
    runOn($db, new Pairs([['old.com', 'old.com.au']]), ['meta'], ['dryRun' => false, 'pageSize' => 1]);
    $v = \array_count_values(\array_column($db->rows('meta'), 'meta_value'));
    check('a composite key, one row a page: each row once', $v === ['old.com.au' => 5], j($v));
});

group('SearchReplace: too long, refused, fatal', static function (): void {
    $mk = static function (): FakeConnector {
        return new FakeConnector('wp', ['short' => [
            'columns' => ['id' => INT, 'code' => ['type' => 'varchar', 'maxChars' => 20], 'note' => ['type' => 'text']],
            'indexes' => ['PRIMARY' => ['columns' => ['id']]],
            'rows'    => [
                ['id' => '1', 'code' => 'http://old.com/abcd', 'note' => 'x'],
                ['id' => '2', 'code' => 'http://old.com/abcde', 'note' => 'see http://old.com'],
                ['id' => '3', 'code' => 'http://old.com/ééé', 'note' => 'x'],
            ],
        ]]);
    };
    $db = $mk();
    [$r] = runOn($db, domainPairs(), ['short']);
    $f = $r->toArray()['failures'];
    check('dry run: a value too long for its column is refused and listed', \count($f) === 1 && $f[0]['key'] === 'id=2' && $f[0]['errno'] === 1406 && $r->totals()['failed'] === 1, j($f));
    $db = $mk();
    [$r] = runOn($db, domainPairs(), ['short'], ['dryRun' => false]);
    $rows = $db->rows('short');
    check('real run: exactly the limit fits (20 characters)', $rows[0]['code'] === 'https://new.com/abcd', j($rows[0]));
    check('  one character more is refused, never cut; the row\'s other column still goes', $rows[1]['code'] === 'http://old.com/abcde' && $rows[1]['note'] === 'see https://new.com' && $db->truncations === [], j($rows[1]));
    check('  a varchar counts characters, not bytes (19 characters, 22 bytes fit)', $rows[2]['code'] === 'https://new.com/ééé', j($rows[2]));

    // A refusal MySQL makes itself: listed, the run goes on.
    $db = fixture();
    $db->failWhen = static function (string $sql, array $params): ?DbException {
        return \strpos($sql, 'UPDATE') === 0 && \in_array('2', $params, true) ? new DbException("Incorrect string value", 1366) : null;
    };
    [$r] = runOn($db, domainPairs(), ['wp_options'], ['dryRun' => false]);
    $got = column($db, 'wp_options', 'option_id', 'option_value');
    check('a row MySQL refuses is listed and counted; the others are written', $r->totals()['failed'] === 1 && $got['2'] === 'http://www.old.com' && $got['3'] === wpOptionsExpected()['3'] && $r->fatalError() === null, j($r->toArray()['failures']));

    // The connection is lost in the second page: that page is rolled back,
    // the cursor points before it, and resuming changes each row once.
    $grow = new Pairs([['old.com', 'old.com.au']]);
    $db = fixture();
    $n  = 0;
    $db->failWhen = static function (string $sql) use (&$n): ?DbException {
        if (\strpos($sql, 'UPDATE') === 0 && ++$n === 4) {
            return new DbException('MySQL server has gone away', 2006);
        }
        return null;
    };
    [$r, $next] = runOn($db, $grow, ['wp_options'], ['dryRun' => false, 'pageSize' => 3]);
    $got = column($db, 'wp_options', 'option_id', 'option_value');
    check('fatal: the report says so', $r->fatalError() !== null && \strpos((string) $r->fatalError(), 'rolled back') !== false, (string) $r->fatalError());
    check('fatal: the cursor points before the failed page', $next === ['table' => 0, 'key' => ['3']], j($next));
    check('fatal: the page before is kept, the failed one rolled back', $got['3'] !== wpOptionsRows()[2]['option_value'] && $got['4'] === wpOptionsRows()[3]['option_value'], j([$got['3'], $got['4']]));
    $db->failWhen = null;
    runOn($db, $grow, ['wp_options'], ['dryRun' => false, 'pageSize' => 3], $next);
    $vals = \array_column($db->rows('wp_options'), 'option_value');
    $twice = \array_filter($vals, static function ($v): bool {
        return \strpos((string) $v, 'old.com.au.au') !== false;
    });
    $left = \array_filter($vals, static function ($v): bool {
        return \preg_match('/old\.com(?!\.au)/', (string) $v) === 1;
    });
    check('resumed: every row changed exactly once', $twice === [] && \count($left) === 2, j(['twice' => $twice, 'left' => $left]));
    $db = fixture();
    $db->failWhen = static function (string $sql): ?DbException {
        return \strpos($sql, 'SELECT `option_id`') === 0 ? new DbException('Lost connection to MySQL server during query', 2013) : null;
    };
    [$r, $next] = runOn($db, domainPairs(), ['wp_options', 'wp_posts'], ['dryRun' => false]);
    check('lost on a read: fatal, and the run stops there', $r->fatalError() !== null && $next === ['table' => 0, 'key' => null], j($next));
    $db = fixture();
    $db->failWhen = static function (string $sql): ?DbException {
        return \strpos($sql, 'SELECT `option_id`') === 0 ? new DbException('SELECT command denied', 1142) : null;
    };
    [$r, $next] = runOn($db, domainPairs(), ['wp_options', 'wp_posts'], ['dryRun' => false]);
    check('a table MySQL refuses to read: skipped and said, the next one runs', $next === null && $r->tableStats('wp_options')['skipped'] === 'read_error' && $db->rows('wp_posts')[0]['guid'] === 'https://new.com/?p=1');
});

group('SearchReplace: the SQL filter', static function (): void {
    $db = new FakeConnector('wp', ['t' => [
        'columns' => ['id' => INT, 'v' => ['type' => 'text']],
        'indexes' => ['PRIMARY' => ['columns' => ['id']]],
        'rows'    => [
            ['id' => '1', 'v' => 'save 100%_off! now'],
            ['id' => '2', 'v' => 'save 100x-off! now'],
            ['id' => '3', 'v' => 'save 100%Xoff! now'],
            ['id' => '4', 'v' => 'a!b'],
            ['id' => '5', 'v' => 'ab'],
        ],
    ]]);
    [$r] = runOn($db, new Pairs([['100%_off!', 'deal'], ['a!b', 'c']]), ['t'], ['dryRun' => false]);
    $v = column($db, 't', 'id', 'v');
    check('% _ and ! in a search are literal in the filter: the rows holding it are found', $v['1'] === 'save deal now' && $v['4'] === 'c', j($v));
    check('  and only those are read', $r->tableStats('t')['read'] === 2, j($r->tableStats('t')));
    $db = fixture();
    [$rx] = runOn($db, new Pairs([['#https?://(www\.)?old\.com#', 'https://new.com']], true), ['wp_posts'], ['dryRun' => false]);
    check('regex: every row read, only the rows that change counted and written', $rx->tableStats('wp_posts')['read'] === 3 && $rx->tableStats('wp_posts')['changed'] === 2 && \count(updatesOf($db)) === 2, j($rx->tableStats('wp_posts')));
    $sel = $db->statements('SELECT');
    $last = \end($sel);
    check('regex: no filter, every row read and rewritten', \strpos($last['sql'], 'LIKE') === false && $db->rows('wp_posts')[0]['guid'] === 'https://new.com/?p=1', $last['sql']);
    $db = fixture();
    runOn($db, domainPairs(), ['wp_options', 'no_such_table', 'wp_posts'], ['dryRun' => false]);
    check('a table not found is skipped, the others run', $db->rows('wp_posts')[0]['guid'] === 'https://new.com/?p=1');
    $odd = 'we`ird ta;ble';
    $db = new FakeConnector('wp', [$odd => [
        'columns' => ['i`d' => INT, 'va`l' => ['type' => 'text']],
        'indexes' => ['PRIMARY' => ['columns' => ['i`d']]],
        'rows'    => [['i`d' => '1', 'va`l' => 'http://old.com']],
    ]]);
    runOn($db, domainPairs(), [$odd], ['dryRun' => false]);
    check('names with a backtick and a semicolon are quoted', $db->rows($odd)[0]['va`l'] === 'https://new.com');
});

group('SearchReplace: other character sets, binary columns', static function (): void {
    $mk = static function (): FakeConnector {
        return new FakeConnector('wp', ['legacy' => [
            'columns' => [
                'id'  => INT,
                'val' => ['type' => 'varchar', 'maxChars' => 100, 'charset' => 'latin1'],
                'ser' => ['type' => 'text', 'charset' => 'latin1'],
                'u16' => ['type' => 'text', 'charset' => 'utf16'],
                'raw' => ['type' => 'blob'],
                'js'  => ['type' => 'json', 'charset' => ''],
            ],
            'indexes' => ['PRIMARY' => ['columns' => ['id']]],
            'rows'    => [
                ['id' => '1', 'val' => "caf\xe9 http://old.com", 'ser' => 'a:1:{s:3:"url";s:19:"http://old.com/caf' . "\xe9" . '";}', 'u16' => 'x', 'raw' => 'http://old.com/bin', 'js' => '{"u":"http://old.com"}'],
            ],
        ]]);
    };
    $db = $mk();
    [$r] = runOn($db, new Pairs([['http://old.com', 'https://new.com'], ['café', 'coffee']]), ['legacy'], ['dryRun' => false]);
    $row = $db->rows('legacy')[0];
    check('latin1: its own bytes kept around the change', $row['val'] === "caf\xe9 https://new.com", \bin2hex((string) $row['val']));
    check('latin1: a serialized length counted in its own bytes', $row['ser'] === 'a:1:{s:3:"url";s:20:"https://new.com/caf' . "\xe9" . '";}', \bin2hex((string) $row['ser']));
    check('latin1: the non-ASCII pair is not applied there, and that is said', \count(\array_filter($r->toArray()['warnings'], static function (string $w): bool {
        return \strpos($w, 'café') !== false;
    })) === 1, j($r->toArray()['warnings']));
    check('utf16: left out, said', \count(\array_filter($r->toArray()['warnings'], static function (string $w): bool {
        return \strpos($w, 'u16') !== false;
    })) === 1);
    check('a blob is left without the binary option', $row['raw'] === 'http://old.com/bin');
    check('a json column (no limit) is rewritten', $row['js'] === '{"u":"https://new.com"}', (string) $row['js']);
    $db = $mk();
    runOn($db, new Pairs([['http://old.com', 'https://new.com']]), ['legacy'], ['dryRun' => false, 'binary' => true]);
    check('a blob is rewritten with the binary option', $db->rows('legacy')[0]['raw'] === 'https://new.com/bin');
});

// ---------------------------------------------------------------------------- the command line, past the connection

group('Cli::work (over a fake connection)', static function (): void {
    $work = static function (FakeConnector $db, array $args, ?Pairs $pairs = null): array {
        $out = \fopen('php://memory', 'w+b');
        $err = \fopen('php://memory', 'w+b');
        $in  = \fopen('php://memory', 'rb');
        $cli = new Cli($out, $err, $in);
        $m   = new \ReflectionMethod(Cli::class, 'work');
        if (\PHP_VERSION_ID < 80100) {
            $m->setAccessible(true);
        }
        $p    = Cli::parse($args);
        $code = $m->invoke($cli, $db, $p['options'], $pairs ?? domainPairs());
        \rewind($out);
        \rewind($err);
        return [$code, (string) \stream_get_contents($out), (string) \stream_get_contents($err)];
    };
    $db = fixture();
    [$code, $out] = $work($db, ['--tables=wp_options,wp_posts']);
    check('without --run: a dry run, nothing written, exit 0', $code === 0 && updatesOf($db) === [] && \strpos($out, 'DRY RUN') !== false, $out);
    $db = fixture();
    [$code, $out] = $work($db, ['-z', '--tables=wp_posts']);
    check('-z: a dry run (srdb.cli.php\'s flag)', $code === 0 && updatesOf($db) === [], $out);
    $db = fixture();
    [$code] = $work($db, ['--run', '--tables=wp_posts', '--exclude-columns=wp_posts.guid']);
    check('--run writes; --exclude-columns holds', $code === 0 && $db->rows('wp_posts')[0]['post_content'] === 'Go to https://new.com/page' && $db->rows('wp_posts')[0]['guid'] === 'http://old.com/?p=1');
    $db = fixture();
    [$code, $out] = $work($db, ['--run', '--tables=wp_po*', '--json']);
    $js = \json_decode($out, true);
    check('--json: the report as JSON', \is_array($js) && $js['dryRun'] === false && $js['tables'] === ['wp_posts'] && $js['report']['totals']['changed'] === 2, $out);
    $db = fixture();
    [$code] = $work($db, ['--tables=wp_posts_nope']);
    check('a --tables that matches nothing: exit 1', $code === Cli::EXIT_USAGE);
    $short = new FakeConnector('wp', ['short' => [
        'columns' => ['id' => INT, 'code' => ['type' => 'varchar', 'maxChars' => 20]],
        'indexes' => ['PRIMARY' => ['columns' => ['id']]],
        'rows'    => [['id' => '1', 'code' => 'http://old.com/abcde']],
    ]]);
    [$code] = $work($short, []);
    check('a row that would be refused: exit 3, in a dry run too', $code === Cli::EXIT_FAILED);
    $db = fixture();
    $db->failWhen = static function (string $sql): ?DbException {
        return \strpos($sql, 'SELECT `option_id`') === 0 ? new DbException('gone', 2006) : null;
    };
    [$code] = $work($db, ['--tables=wp_options']);
    check('a run stopped by an error: exit 4', $code === Cli::EXIT_STOPPED);
    check('-z means --dry-run, never --run', Cli::parse(['-z'])['options'] === ['dry-run' => true]);
    $e = [];
    check('--tables=wp_posts is that table, not wp_posts_old', Cli::plan(['wp_posts', 'wp_posts_old', 'old_wp_posts'], 'wp_posts', '', $e) === ['wp_posts'] && $e === []);
    $out = \fopen('php://memory', 'w+b');
    $err = \fopen('php://memory', 'w+b');
    $code = (new Cli($out, $err, \fopen('php://memory', 'rb')))->run(['--run', '--dry-run', '--search=a', '--replace=b']);
    check('--run with --dry-run: refused', $code === Cli::EXIT_USAGE);
});

// ---------------------------------------------------------------------------- pure checks tests/unit.php lacks

group('Pure: DomainVariants, Pairs', static function (): void {
    $g = DomainVariants::generate('old.com', 'new.com', true, 'apex');
    check('www mode « apex »: every target without www', $g['pairs'] === [
        ['https://www.old.com', 'https://new.com'], ['http://www.old.com', 'https://new.com'], ['//www.old.com', '//new.com'],
        ['https://old.com', 'https://new.com'], ['http://old.com', 'https://new.com'], ['//old.com', '//new.com'],
    ], j($g['pairs']));
    $g = DomainVariants::generate('old.com', 'new.com', false, 'preserve');
    check('force HTTPS off: http stays http', $g['pairs'][1] === ['http://www.old.com', 'http://www.new.com'] && $g['pairs'][4] === ['http://old.com', 'http://new.com']);
    check('an empty domain: refused', \strpos(throwsE(static function (): void {
        DomainVariants::generate('', 'new.com');
    }), 'both') !== false);
    $k = new Pairs([['old', 'new'], ['é', 'e']], false, true);
    check('asciiOnly keeps the keys option when it drops a pair', $k->asciiOnly()[0]->rewritesKeys() && \count($k->asciiOnly()[1]) === 1);
    [$a, $d] = (new Pairs([['old', 'neé']]))->asciiOnly();
    check('asciiOnly drops a pair whose replacement is not ASCII', $a->isEmpty() && \count($d) === 1);
    $f = Pairs::fromInput(['mode' => 'text', 'pairs' => [['a', 'b']], 'keys' => true]);
    check('fromInput (text): pairs and the keys option', $f->pairs() === [['a', 'b']] && $f->rewritesKeys() && !$f->isRegex());
    $f = Pairs::fromInput(['mode' => 'text', 'pairs' => [['/a/', 'b']], 'regex' => true]);
    check('fromInput (text): the regex option', $f->isRegex());
    check('pairs apply in their order', (new Pairs([['a', 'b'], ['b', 'c']]))->apply('a') === 'c');
    $two = new Pairs([['/(a+)+$/', 'x'], ['/z/', 'y']], true);
    \ini_set('pcre.backtrack_limit', '1000');
    \ini_set('pcre.jit', '0');
    $r = ValueReplacer::replace(\str_repeat('a', 5000) . 'bz', $two);
    \ini_restore('pcre.backtrack_limit');
    \ini_restore('pcre.jit');
    check('regex: a failing pattern among two leaves the value as it was', !$r['modified'] && $r['value'] === \str_repeat('a', 5000) . 'bz' && $r['shape'] === 'regex-error', j($r['shape']));
});

group('Pure: serialized values', static function (): void {
    $dom = domainPairs();
    check('looks(): scalars, null; not other letters', SerializedValue::looks('b:0;') && SerializedValue::looks('i:-5;') && SerializedValue::looks('d:1.5;') && SerializedValue::looks('N;') && !SerializedValue::looks('x:1:{}') && !SerializedValue::looks('a:1'));
    $r = SerializedValue::replace('b:1;', $dom, 0);
    check('a scalar holds no text', !$r['modified'] && $r['shape'] === 'serialized');
    check('readsBack: b:0; yes; cut short or a wrong length, no', SerializedValue::readsBack('b:0;') && !SerializedValue::readsBack('a:1:{i:0;s:1:"x";') && !SerializedValue::readsBack('s:3:"ab";'));
    $v = 'a:4:{i:0;i:-5;i:1;d:1.0E+25;i:2;d:-INF;i:3;s:15:"https://old.com";}';
    $r = SerializedValue::replace($v, $dom, 0);
    check('negative ints, exponents, INF are read', $r['modified'] && !$r['unsafe'] && $r['value'] === 'a:4:{i:0;i:-5;i:1;d:1.0E+25;i:2;d:-INF;i:3;s:15:"https://new.com";}', j($r));
    $r = ValueReplacer::replace(\serialize(['t' => 'Café ☕ https://old.com/é']), $dom);
    check('non-ASCII text: lengths in bytes', $r['modified'] && @\unserialize($r['value']) === ['t' => 'Café ☕ https://new.com/é'], $r['value']);
    $r = ValueReplacer::replace('a:2:{i:0;s:0:"";i:1;s:15:"https://old.com";}', $dom);
    check('an empty string beside', $r['value'] === 'a:2:{i:0;s:0:"";i:1;s:15:"https://new.com";}', $r['value']);
    foreach ([
        'a:2:{i:0;s:15:"https://old.com";}',
        'a:1:{i:0;s:15:"https://old.com";',
        'a:1:{i:0;i:x;i:1;s:15:"https://old.com";}',
        'O:8:"stdClass":1:{s:1:"u";s:15:"https://old.com";',
        'O:9:"stdClass":1:{s:1:"u";s:15:"https://old.com";}',
        'a:1:{i:0;C:3:"Foo":99:{s:15:"https://old.com";}}',
        'a:1:{i:0;E:5:"A:B";}s:15:"https://old.com";',
        'a:2:{i:0;s:15:"https://old.com"Xi:1;s:1:"y";}',
    ] as $bad) {
        $r = ValueReplacer::replace($bad, $dom);
        check('malformed, left and flagged: ' . \substr($bad, 0, 32), !$r['modified'] && $r['unsafe'] && $r['value'] === $bad, j($r));
    }
    $deep = 's:15:"https://old.com";';
    for ($i = 0; $i < 40; $i++) {
        $deep = \serialize($deep);
    }
    $r = ValueReplacer::replace($deep, $dom);
    check('strings nested deeper than MAX_DEPTH: the deep part left, flagged; what is rewritten reads back', $r['unsafe'] && (!$r['modified'] || SerializedValue::readsBack($r['value'])), j(['m' => $r['modified'], 'u' => $r['unsafe'], 's' => $r['shape']]));
    $r = ValueReplacer::replace('a:2:{i:0;s:30:"https://old.com/only-sixteen";i:1;s:15:"https://old.com";}', $dom);
    check('a broken value inside an array: the whole value left (no partial rewrite)', !$r['modified'] && $r['unsafe']);
    $r = ValueReplacer::replace(\serialize(['a' => 's:30:"https://old.com/only-sixteen";', 'b' => 'https://old.com']), $dom);
    check('a broken nested value is flagged, its sibling rewritten', $r['modified'] && $r['unsafe'] && \strpos($r['value'], 's:15:"https://new.com"') !== false, j($r));
});

group('Pure: JSON values', static function (): void {
    $dom = domainPairs();
    $r = ValueReplacer::replace('{"d":"{\"u\":\"https:\\\\\/\\\\\/old.com\"}"}', $dom);
    $inner = \json_decode((string) (\json_decode($r['value'], true)['d'] ?? ''), true);
    check('JSON in JSON (escaped twice): rewritten', $r['modified'] && ($inner['u'] ?? '') === 'https://new.com', $r['value']);
    $v = (string) \json_encode([\serialize(['u' => 'https://old.com'])]);
    $r = ValueReplacer::replace($v, $dom);
    $d = \json_decode($r['value'], true);
    check('a JSON list holding a serialized value (decoded route, a list)', $r['modified'] && \is_array($d) && @\unserialize($d[0]) === ['u' => 'https://new.com'], $r['value']);
    foreach ([
        'raw slashes (JavaScript)' => \JSON_UNESCAPED_SLASHES,
        'raw Unicode'              => \JSON_UNESCAPED_UNICODE,
        'zero fractions kept'      => \JSON_PRESERVE_ZERO_FRACTION,
    ] as $label => $flag) {
        $v = (string) \json_encode(['t' => 'Café/é', 'f' => 1.0, 'opt' => \serialize(['u' => 'https://old.com'])], $flag);
        $r = ValueReplacer::replace($v, $dom);
        check("decoded route, $label: rewritten byte for byte", $r['modified'] && !$r['unsafe'] && $r['value'] === (string) \json_encode(['t' => 'Café/é', 'f' => 1.0, 'opt' => \serialize(['u' => 'https://new.com'])], $flag), $r['value']);
    }
    $r = ValueReplacer::replace('{"a":"s:30:\"https://old.com/only-sixteen\";","b":"https://old.com"}', $dom);
    check('decoded route: a broken nested value is flagged, the rest rewritten', $r['modified'] && $r['unsafe'], j($r));
    $r = ValueReplacer::replace('["https://old.com",{"k":[1,2.50,"//old.com"]}]', $dom);
    check('a JSON list by the text route: every other byte kept', $r['value'] === '["https://new.com",{"k":[1,2.50,"//new.com"]}]', $r['value']);
    $r = ValueReplacer::replace('{"name":"Lisa","k":"v"}', new Pairs([['a"', 'c"']]));
    check('a search holding a quote never matches across a string boundary', $r['value'] === '{"name":"Lisa","k":"v"}' && !$r['modified'], $r['value']);
    $r = ValueReplacer::replace('[1,"1"]', new Pairs([['1', '2']]));
    check('a list with « 1 » → « 2 »: the number stays', $r['value'] === '[1,"2"]', $r['value']);
});

group('Pure: Report', static function (): void {
    $main = new Report(5);
    $p1 = $main->blank();
    $p1->count('t', 'read', 2);
    $p1->count('t', 'changed', 1);
    $p1->failure('t', 'id=1', 1406, 'too long');
    $p2 = $main->blank();
    $p2->count('t', 'read', 3);
    $p2->failure('t', 'id=2', 1406, 'too long');
    $p2->failure('t', 'id=2', 1406, 'again', false);
    $main->merge($p1);
    $main->merge($p2);
    $a = $main->toArray();
    check('merge adds the counts of every page', $main->tableStats('t')['read'] === 5 && $main->tableStats('t')['changed'] === 1, j($main->tableStats('t')));
    check('failures: merged and listed; a second refusal of a row listed, not counted', \count($a['failures']) === 3 && $main->totals()['failed'] === 2, j($a));
    $f = new Report();
    $f->fatal('gone');
    $main->merge($f);
    check('a fatal error survives a merge', $main->fatalError() === 'gone');
    $s = new Report();
    $s->skip('x', 'no_columns');
    $main->merge($s);
    check('a skipped table survives a merge', $main->tableStats('x')['skipped'] === 'no_columns' && $main->tableStats('x')['done']);
});

// ---------------------------------------------------------------------------- the audit of December 2026

group('Audit: a binary key through the page\'s cursor (WEB-01)', static function (): void {
    $rows = [];
    $seen = [];
    for ($i = 0; \count($rows) < 40; $i++) {
        // Keys every page cut can land on: bytes that are not UTF-8 (0x80-0xFF) among them.
        $k = \substr(\hash('sha256', 'k' . $i, true), 0, 16);
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $rows[]   = ['id' => $k, 'v' => 'x a ' . $i];
        }
    }
    $db = new FakeConnector('wp', ['uuid' => [
        'columns' => ['id' => ['type' => 'varbinary', 'maxBytes' => 16, 'nullable' => false], 'v' => ['type' => 'varchar', 'maxChars' => 100]],
        'indexes' => ['PRIMARY' => ['columns' => ['id']]],
        'rows'    => $rows,
    ]]);
    $out = new \ReflectionMethod(WebApp::class, 'cursorOut');
    $in  = new \ReflectionMethod(WebApp::class, 'cursorIn');
    if (\PHP_VERSION_ID < 80100) {
        $out->setAccessible(true);
        $in->setAccessible(true);
    }
    $pairs  = new Pairs([['a', 'aa']]);
    $cursor = null;
    $steps  = 0;
    do {
        // One page per step, the cursor sent to the page and back as handleAjax() does.
        [, $next] = runOn($db, $pairs, ['uuid'], ['dryRun' => false, 'pageSize' => 3], $cursor, 1e-9);
        $wire   = \json_decode((string) \json_encode($out->invoke(null, $next), \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), true);
        $cursor = $wire === null ? null : $in->invoke(null, $wire);
    } while ($cursor !== null && ++$steps < 200);
    $values = \array_column($db->rows('uuid'), 'v');
    $once   = \array_filter($values, static function (string $v): bool {
        return \strpos($v, 'x aa ') === 0;
    });
    check('every row changed once: none skipped, none twice', \count($once) === \count($rows), j(\array_values(\array_diff($values, $once))));
    check('  in about one step per page', $steps >= 13 && $steps < 20, (string) $steps);
});

group('Audit: the Domain mode over the engine (DATA-01, DATA-04, DATA-06)', static function (): void {
    $make = static function (): FakeConnector {
        return new FakeConnector('wp', [
            'wp_options' => [
                'columns' => ['id' => BIG, 'v' => ['type' => 'longtext']],
                'indexes' => ['PRIMARY' => ['columns' => ['id']]],
                'rows'    => [
                    ['id' => '1', 'v' => 'https://old.com/x'],
                    ['id' => '2', 'v' => 'https://old.com.au/y'],
                    ['id' => '3', 'v' => 'https://shop.old.com/z'],
                    ['id' => '4', 'v' => \serialize(['u' => 'http://www.old.com/a'])],
                ],
            ],
            'wp_blogs' => [
                'columns' => ['blog_id' => BIG, 'domain' => ['type' => 'varchar', 'maxChars' => 200], 'path' => ['type' => 'varchar', 'maxChars' => 100]],
                'indexes' => ['PRIMARY' => ['columns' => ['blog_id']]],
                'rows'    => [['blog_id' => '1', 'domain' => 'old.com', 'path' => '/'], ['blog_id' => '2', 'domain' => 'shop.old.com', 'path' => '/'], ['blog_id' => '3', 'domain' => 'gold.com', 'path' => '/']],
            ],
        ]);
    };
    $db = $make();
    runOn($db, Pairs::fromInput(['mode' => 'domain', 'domainFrom' => 'old.com', 'domainTo' => 'old.com.au']), ['wp_options'], ['dryRun' => false]);
    [$r] = runOn($db, Pairs::fromInput(['mode' => 'domain', 'domainFrom' => 'old.com', 'domainTo' => 'old.com.au']), ['wp_options'], ['dryRun' => false]);
    $v = column($db, 'wp_options', 'id', 'v');
    check('old.com → old.com.au, run twice: each URL once, old.com.au left', $v['1'] === 'https://old.com.au/x' && $v['2'] === 'https://old.com.au/y' && \unserialize($v['4']) === ['u' => 'https://www.old.com.au/a'] && $r->totals()['changed'] === 0, j($v));
    $db = $make();
    [$r] = runOn($db, domainPairs(['subdomains' => true]), ['wp_options', 'wp_blogs'], ['dryRun' => false]);
    $v = column($db, 'wp_options', 'id', 'v');
    $b = column($db, 'wp_blogs', 'blog_id', 'domain');
    check('subdomains: their URLs and wp_blogs.domain follow, gold.com stays', $v['3'] === 'https://shop.new.com/z' && $b === ['1' => 'new.com', '2' => 'shop.new.com', '3' => 'gold.com'], j([$v, $b]));
    check('  the multisite column is said in a warning', \count(\array_filter($r->toArray()['warnings'], static function (string $w): bool {
        return \strpos($w, 'wp_blogs.domain') === 0;
    })) === 1, j($r->toArray()['warnings']));
    $db = $make();
    runOn($db, domainPairs(), ['wp_options', 'wp_blogs'], ['dryRun' => false]);
    $b = column($db, 'wp_blogs', 'blog_id', 'domain');
    check('without the option: the main domain only', $b === ['1' => 'new.com', '2' => 'shop.old.com', '3' => 'gold.com'] && column($db, 'wp_options', 'id', 'v')['3'] === 'https://shop.old.com/z', j($b));
});

group('Audit: latin1 written through a UTF-8 connection (DATA-11)', static function (): void {
    $value = 'a:1:{s:4:"name";s:21:"' . "caf\xE9" . ' https://old.com";}';
    $db    = new FakeConnector('wp', ['legacy' => [
        'columns' => ['id' => BIG, 'ser' => ['type' => 'text', 'charset' => 'latin1']],
        'indexes' => ['PRIMARY' => ['columns' => ['id']]],
        'rows'    => [['id' => '1', 'ser' => $value]],
    ]]);
    [$r] = runOn($db, domainPairs(), ['legacy'], ['dryRun' => false]);
    $after = column($db, 'legacy', 'id', 'ser')['1'];
    check('rewritten, its length counted as the application counts it, stored as latin1', $after === 'a:1:{s:4:"name";s:21:"' . "caf\xE9" . ' https://new.com";}' && $r->totals()['unsafe'] === 0, \bin2hex((string) $after));
});

group('Audit: a key that does not move on (WEB-01)', static function (): void {
    $inner = new FakeConnector('wp', ['t' => [
        'columns' => ['id' => BIG, 'v' => ['type' => 'text']],
        'indexes' => ['PRIMARY' => ['columns' => ['id']]],
        'rows'    => [['id' => '1', 'v' => 'a'], ['id' => '2', 'v' => 'a'], ['id' => '3', 'v' => 'a']],
    ]]);
    // A server that, asked for the rows after a key, gives the same page again.
    $db = new class ($inner) implements Connector {
        private FakeConnector $db;
        private ?array $firstPage = null;

        public function __construct(FakeConnector $db)
        {
            $this->db = $db;
        }

        public function driver(): string
        {
            return 'fake';
        }

        public function serverVersion(): string
        {
            return 'fake';
        }

        public function select(string $sql, array $params = []): array
        {
            $rows = $this->db->select($sql, $params);
            if (\strpos($sql, ') > (') === false && \strpos($sql, 'LIMIT') !== false) {
                $this->firstPage = $rows;
            } elseif (\strpos($sql, ') > (') !== false && $this->firstPage !== null) {
                return $this->firstPage;
            }
            return $rows;
        }

        public function execute(string $sql, array $params = []): int
        {
            return $this->db->execute($sql, $params);
        }

        public function begin(): void
        {
            $this->db->begin();
        }

        public function commit(): void
        {
            $this->db->commit();
        }

        public function rollback(): void
        {
            $this->db->rollback();
        }

        public function close(): void
        {
            $this->db->close();
        }
    };
    $report = new Report();
    $engine = new SearchReplace(new Database($db), new Pairs([['a', 'aa']]), ['dryRun' => false, 'pageSize' => 2]);
    $next   = $engine->run(['t'], null, 0.0, $report);
    check('the run stops, says why, and the page is not read twice', $next !== null && \strpos((string) $report->fatalError(), 'do not move on') !== false
        && \array_column($inner->rows('t'), 'v') === ['aa', 'aa', 'a'], j([$report->fatalError(), \array_column($inner->rows('t'), 'v')]));
});

group('Audit: the session\'s character set (DATA-12)', static function (): void {
    $session = static function (string $driver, string $after, bool $knowsUtf8mb4, bool $honoursSetNames = true): Connector {
        return new class ($driver, $after, $knowsUtf8mb4, $honoursSetNames) implements Connector {
            public array $log = [];
            private string $driver;
            private string $charset;
            private bool $knowsUtf8mb4;
            private bool $honours;

            public function __construct(string $driver, string $charset, bool $knowsUtf8mb4, bool $honours)
            {
                $this->driver       = $driver;
                $this->charset      = $charset;
                $this->knowsUtf8mb4 = $knowsUtf8mb4;
                $this->honours      = $honours;
            }

            public function driver(): string
            {
                return $this->driver;
            }

            public function serverVersion(): string
            {
                return 'fake';
            }

            public function select(string $sql, array $params = []): array
            {
                $this->log[] = $sql;
                if (\strpos($sql, '@@character_set') !== false) {
                    return [['client' => $this->charset, 'conn' => $this->charset, 'results' => $this->charset]];
                }
                if (\strpos($sql, 'SHOW CHARACTER SET') === 0) {
                    return $this->knowsUtf8mb4 ? [['Charset' => 'utf8mb4']] : [];
                }
                return [];
            }

            public function execute(string $sql, array $params = []): int
            {
                $this->log[] = $sql;
                if (\preg_match('/^SET NAMES (\w+)/', $sql, $m) === 1) {
                    if ($m[1] === 'utf8mb4' && !$this->knowsUtf8mb4) {
                        throw new DbException("Unknown character set: 'utf8mb4'", 1115);
                    }
                    if ($this->honours) {
                        $this->charset = $m[1];
                    }
                }
                return 0;
            }

            public function begin(): void
            {
            }

            public function commit(): void
            {
            }

            public function rollback(): void
            {
            }

            public function close(): void
            {
            }
        };
    };
    $pdo = $session('pdo', 'latin1', true);
    Database::prepareSession($pdo);
    check('PDO: SET NAMES utf8mb4 sent (its handshake alone may be overridden), then checked', \in_array('SET NAMES utf8mb4', $pdo->log, true));
    check('  strict mode asked for', (bool) \preg_grep('/STRICT_ALL_TABLES/', $pdo->log));
    check('a server that keeps latin1: refused, nothing read', \strpos(throwsE(static function () use ($session): void {
        Database::prepareSession($session('pdo', 'latin1', true, false));
    }), 'utf8mb4') !== false);
    check('utf8 (3 bytes) from a server that has utf8mb4: refused', throwsE(static function () use ($session): void {
        Database::prepareSession($session('mysqli', 'utf8mb3', true));
    }) !== '');
    check('utf8 from a server too old for utf8mb4: accepted', throwsE(static function () use ($session): void {
        Database::prepareSession($session('pdo', 'latin1', false));
    }) === '');
});

group('A table without a key, value by value', static function (): void {
    $make = static function (): FakeConnector {
        return new FakeConnector('wp', ['nokey' => [
            'columns' => [
                'msg'   => ['type' => 'text'],
                'lat'   => ['type' => 'text', 'charset' => 'latin1'],
                'short' => ['type' => 'varchar', 'maxChars' => 20],
                'other' => ['type' => 'text'],
            ],
            'rows' => [
                ['msg' => 'see https://old.com/a', 'lat' => "caf\xE9 https://old.com", 'short' => 'https://old.com/a', 'other' => 'https://old.com/o'],
                ['msg' => 'see https://old.com/a', 'lat' => 'none', 'short' => 'none', 'other' => 'https://old.com/o'],
                ['msg' => 'see https://old.com/a', 'lat' => 'none', 'short' => 'none', 'other' => 'none'],
                ['msg' => 'https://old.com/b', 'lat' => 'none', 'short' => 'none', 'other' => 'none'],
                ['msg' => 'https://old.com.au/kept', 'lat' => 'none', 'short' => 'none', 'other' => 'none'],
                ['msg' => 'none', 'lat' => 'a:1:{i:0;s:21:"' . "caf\xE9" . ' https://old.com";}', 'short' => 'none', 'other' => 'none'],
            ],
        ]]);
    };
    $long = Pairs::fromInput(['mode' => 'domain', 'domainFrom' => 'old.com', 'domainTo' => 'a-much-longer-domain.example']);
    $opts = ['exclude' => 'nokey.other'];

    $db = $make();
    [$r] = runOn($db, $long, ['nokey'], $opts);
    $s = $r->tableStats('nokey');
    check('dry run: every row holding a value counted, nothing written', updatesOf($db) === [] && $s['read'] === 8 && $s['changed'] === 6 && $s['failed'] === 1 && $s['skipped'] === null, j($s));
    check('  the sample says how many rows hold the value', (bool) \array_filter($r->toArray()['samples']->nokey ?? [], static function (array $x): bool {
        return $x['key'] === 'no key, 3 rows';
    }), j($r->toArray()['samples']));

    // A real run, one value per page, the cursor through the page's transport.
    $db  = $make();
    $out = new \ReflectionMethod(WebApp::class, 'cursorOut');
    $in  = new \ReflectionMethod(WebApp::class, 'cursorIn');
    if (\PHP_VERSION_ID < 80100) {
        $out->setAccessible(true);
        $in->setAccessible(true);
    }
    $cursor = null;
    $steps  = 0;
    $total  = new Report(50);
    do {
        [, $next] = runOn($db, $long, ['nokey'], $opts + ['dryRun' => false, 'pageSize' => 1], $cursor, 1e-9, $total);
        $wire   = \json_decode((string) \json_encode($out->invoke(null, $next), \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), true);
        $cursor = $wire === null ? null : $in->invoke(null, $wire);
    } while ($cursor !== null && ++$steps < 50);
    $rows = $db->rows('nokey');
    check('every row holding a value changed, duplicates too; a longer host left', \array_column($rows, 'msg') === [
        'see https://a-much-longer-domain.example/a', 'see https://a-much-longer-domain.example/a', 'see https://a-much-longer-domain.example/a',
        'https://a-much-longer-domain.example/b', 'https://old.com.au/kept', 'none',
    ], j(\array_column($rows, 'msg')));
    check('  latin1: its own bytes, a serialized length counted in UTF-8 as its application does', $rows[0]['lat'] === "caf\xE9 https://a-much-longer-domain.example"
        && $rows[5]['lat'] === 'a:1:{i:0;s:42:"' . "caf\xE9" . ' https://a-much-longer-domain.example";}', \bin2hex((string) $rows[5]['lat']));
    check('  too long for its column: refused, left, listed', $rows[0]['short'] === 'https://old.com/a' && $total->totals()['failed'] === 1, j($total->toArray()['failures']));
    check('  an excluded column never written', \array_column($rows, 'other') === ['https://old.com/o', 'https://old.com/o', 'none', 'none', 'none', 'none']);
    check('  in about one step per value', $steps >= 5 && $steps < 12, (string) $steps);
    check('  real counts: the rows MySQL changed', $total->totals()['changed'] === 6, j($total->totals()));

    // A batch MySQL refuses: written again value by value, the refused one said.
    $db = $make();
    $db->failWhen = static function (string $sql, array $params): ?DbException {
        return \strpos($sql, 'UPDATE') === 0 && \in_array(\bin2hex('https://old.com/b'), $params, true) ? new DbException('Incorrect string value', 1366) : null;
    };
    [$r] = runOn($db, domainPairs(), ['nokey'], $opts + ['dryRun' => false]);
    $msg = \array_column($db->rows('nokey'), 'msg');
    check('a refused value is listed; the others of its batch are written', $msg[0] === 'see https://new.com/a' && $msg[3] === 'https://old.com/b' && $r->totals()['failed'] === 1 && $r->fatalError() === null, j([$msg, $r->toArray()['failures']]));

    // Regular expressions: left, every row counted.
    $db = $make();
    [$r] = runOn($db, new Pairs([['#https?://old\.com#', 'https://new.com']], true), ['nokey'], ['dryRun' => false]);
    check('regular expressions: left, its rows counted, said', updatesOf($db) === [] && $r->tableStats('nokey')['skipped'] === 'no_primary_key' && $r->totals()['unsafe'] === 6
        && (bool) \preg_grep('/regular expressions/', $r->toArray()['warnings']), j($r->toArray()['warnings']));
});

echo "\n" . ($fails === 0 ? "ALL $count CHECKS PASSED" : "$fails OF $count CHECKS FAILED") . ' (PHP ' . \PHP_VERSION . ")\n";
exit($fails === 0 ? 0 : 1);
