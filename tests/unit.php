<?php

declare(strict_types=1);

/**
 * DB Search & Replace — the tests that need no database.
 *
 *   php tests/unit.php
 *
 * The pairs, the rewrite of a value (text, serialized, objects, JSON,
 * regular expressions), the Domain mode, the preview, the report, the
 * command line's arguments, the credentials, and the web side's refusals.
 * Under every supported version, with every warning shown:
 *
 *   for v in 74 83 84 85; do C:/php/$v/php.exe -d error_reporting=-1 tests/unit.php | tail -1; done
 */

namespace Astral360\SearchReplace;

require __DIR__ . '/../lib/autoload.php';

\error_reporting(-1);
\set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    throw new \ErrorException($str, 0, $no, $file, $line);
});

$fails = 0;
$count = 0;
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

function throws(callable $fn): string
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return \get_class($e) . ': ' . $e->getMessage();
    }
    return '';
}

$dom = new Pairs(DomainVariants::generate('old.com', 'new.com')['pairs']);
$rep = static function (string $v, ?Pairs $p = null) use ($dom): array {
    return ValueReplacer::replace($v, $p ?? $dom);
};

// ---------------------------------------------------------------------------
echo "Pairs\n";
$p = new Pairs([['https://old.com', 'https://new.com'], ['', 'x'], ['a', 'a']]);
check('an empty search, a pair that changes nothing: dropped', \count($p->pairs()) === 1);
check('mayMatch: the raw form', $p->mayMatch('see https://old.com/x'));
check('mayMatch: the JSON-escaped form', $p->mayMatch('{"u":"https:\/\/old.com\/x"}'));
check('mayMatch: JSON in JSON (escaped twice)', $p->mayMatch('{"d":"{\"u\":\"https:\\\\\/\\\\\/old.com\"}"}'));
check('mayMatch: nothing', !$p->mayMatch('https://other.com'));
check('apply: both forms', $p->apply('https://old.com and https:\/\/old.com') === 'https://new.com and https:\/\/new.com');
check('jsonTextSafe: URLs, yes', $dom->jsonTextSafe());
check('jsonTextSafe: « 1 » could touch a number, no', !(new Pairs([['1', '2']]))->jsonTextSafe());
check('jsonTextSafe: « true » could touch a literal, no', !(new Pairs([['true', 'yes']]))->jsonTextSafe());
[$ascii, $dropped] = (new Pairs([['old.com', 'new.com'], ['café', 'thé']]))->asciiOnly();
check('asciiOnly: the non-ASCII pair goes, and is returned', \count($ascii->pairs()) === 1 && \count($dropped) === 1 && $dropped[0][0] === 'café');
$q = new Pairs([['a"b', 'c"d']]);
check('a pair with a quote: its raw form never goes into JSON', $q->applyJsonText('{"k":"a\"b"}') === '{"k":"c\"d"}');
check('idempotent: old.com → new.com', $dom->idempotent());
check('not idempotent: old.com → old.com.au', !(new Pairs([['old.com', 'old.com.au']]))->idempotent());
check('needles: the raw and escaped forms, for the SQL filter', \in_array('https:\/\/old.com', $p->needles(), true) && \in_array('https://old.com', $p->needles(), true));
check('a search that is not UTF-8: refused', throws(static function (): void { new Pairs([["caf\xe9", 'x']]); }) !== '');
check('fromInput: nothing to search: refused', \strpos(throws(static function (): void { Pairs::fromInput(['mode' => 'text', 'pairs' => []]); }), 'search for') !== false);
check('fromInput: domain mode', \count(Pairs::fromInput(['mode' => 'domain', 'domainFrom' => 'a.com', 'domainTo' => 'b.com'])->pairs()) === 6);

echo "Pairs: regular expressions\n";
$rx = new Pairs([['#https?://(www\.)?old\.com#', 'https://new.com']], true);
check('regex: applied', $rx->apply('go http://www.old.com/x') === 'go https://new.com/x');
check('regex: no SQL filter, every row is read', $rx->needles() === [] && $rx->mayMatch('anything'));
check('regex: matches() tells', $rx->matches('https://old.com') && !$rx->matches('nothing'));
check('regex: never idempotent', !$rx->idempotent());
check('regex: a bad pattern is refused', \strpos(throws(static function (): void { new Pairs([['/(unclosed/', 'x']], true); }), 'not a valid regular expression') !== false);
check('regex: no delimiters is refused', throws(static function (): void { new Pairs([['old.com', 'x']], true); }) !== '');
check('regex: the e modifier is refused', throws(static function (): void { new Pairs([['/x/e', 'y']], true); }) !== '');
check('regex: $1 in the replacement', (new Pairs([['/(\d+) items/', '$1 things']], true))->apply('3 items') === '3 things');
$bad = new Pairs([['/(a+)+$/', 'x']], true);
\ini_set('pcre.backtrack_limit', '1000');
\ini_set('pcre.jit', '0');
$r = ValueReplacer::replace(\str_repeat('a', 5000) . 'b', $bad);
check('regex: a pattern that fails on a value leaves it as it is, flagged', !$r['modified'] && $r['unsafe'] && $r['shape'] === 'regex-error', \json_encode($r) ?: '');
\ini_restore('pcre.backtrack_limit');
\ini_restore('pcre.jit');
$r = ValueReplacer::replace(\serialize(['u' => 'http://old.com/a', 'n' => 'x']), $rx);
$back = \unserialize($r['value']);
check('regex: inside a serialized value, lengths counted again', \is_array($back) && $back['u'] === 'https://new.com/a', $r['value']);
$r = ValueReplacer::replace('{"u":"http:\/\/old.com\/a"}', $rx);
check('regex: inside JSON, on the decoded string', $r['value'] === '{"u":"https:\/\/new.com\/a"}', $r['value']);
$anchored = new Pairs([['/^https:\/\/old\.com$/', 'https://new.com']], true);
$r = ValueReplacer::replace(\serialize(['home' => 'https://old.com']), $anchored);
check('regex: an anchored pattern applies to each decoded string', \strpos($r['value'], 's:15:"https://new.com"') !== false, $r['value']);

// ---------------------------------------------------------------------------
echo "ValueReplacer: text\n";
$r = $rep('Visit http://www.old.com and //old.com/img.png');
check('the six forms, the long before the short', $r['value'] === 'Visit https://www.new.com and //new.com/img.png' && $r['modified'] && $r['shape'] === 'plain', $r['value']);
check('a value without the search: as it is', $rep('nothing here')['modified'] === false);
$r = $rep('a: https://old.com is the answer;');
check('« a: … ; » is not serialized: text', $r['shape'] === 'plain' && $r['value'] === 'a: https://new.com is the answer;', $r['shape']);
$r = $rep('[gallery link="https://old.com/x"]');
check('a shortcode that looks like JSON: text', $r['shape'] === 'plain' && \strpos($r['value'], 'https://new.com/x') !== false, $r['shape']);

echo "ValueReplacer: serialized\n";
$ser = \serialize(['siteurl' => 'https://old.com', 'n' => 3, 'f' => 1.5, 'nested' => ['https://old.com/a']]);
$r = $rep($ser);
$back = \unserialize($r['value']);
check('lengths counted again, the value reads back', \is_array($back) && $back['siteurl'] === 'https://new.com' && $back['nested'][0] === 'https://new.com/a' && $back['n'] === 3 && $back['f'] === 1.5, $r['value']);
check('  shape serialized, nothing left', $r['shape'] === 'serialized' && !$r['unsafe']);
$r = $rep(\serialize(['data' => \serialize(['url' => 'http://old.com'])]));
$back = \unserialize($r['value']);
check('serialized in serialized: both levels read back', \is_array($back) && \unserialize($back['data']) === ['url' => 'https://new.com'], $r['value']);
$r = $rep(\serialize(['json' => '{"u":"https:\/\/old.com"}']));
$back = \unserialize($r['value']);
check('JSON in serialized: its escaped form replaced', \is_array($back) && $back['json'] === '{"u":"https:\/\/new.com"}', $r['value']);
$broken = 's:30:"https://old.com/only-sixteen";';
$r = $rep($broken);
check('a serialized value that does not read: left, flagged', $r['value'] === $broken && !$r['modified'] && $r['unsafe'] && $r['shape'] === 'serialized-unreadable', \json_encode($r) ?: '');
$r = $rep("  " . \serialize(['https://old.com']) . "\n");
check('white space around it kept', \strpos($r['value'], '  a:1:{') === 0 && \substr($r['value'], -1) === "\n" && \is_array(\unserialize(\trim($r['value']))), \json_encode($r['value']) ?: '');
check('b:0; and N;: nothing to do', !$rep('b:0;')['modified'] && !$rep('N;')['modified']);
$raw = 'a:2:{s:1:"f";d:0.1000000000000000055511151231257827;s:1:"u";s:15:"https://old.com";}';
$r = $rep($raw);
check('a float is kept byte for byte (no re-serialize)', $r['value'] === 'a:2:{s:1:"f";d:0.1000000000000000055511151231257827;s:1:"u";s:15:"https://new.com";}', $r['value']);
$r = $rep('a:1:{s:15:"https://old.com";s:1:"x";}');
check('keys are kept, and a key holding a search is reported', $r['value'] === 'a:1:{s:15:"https://old.com";s:1:"x";}' && !$r['modified'] && $r['unsafe'] && $r['shape'] === 'serialized-key', \json_encode($r) ?: '');
$r = $rep('a:2:{s:15:"https://old.com";s:15:"https://old.com";s:1:"k";s:1:"x";}');
check('  a kept key beside a rewritten value: both said', $r['modified'] && $r['unsafe'] && $r['shape'] === 'serialized-key' && \strpos($r['value'], 's:15:"https://old.com";s:15:"https://new.com"') !== false, $r['value']);
$r = $rep('a:1:{s:3:"url";s:15:"https://old.com";}');
check('  a key without the search: nothing said', $r['modified'] && !$r['unsafe'] && $r['shape'] === 'serialized');
$withKeys = Pairs::fromInput(['mode' => 'domain', 'domainFrom' => 'old.com', 'domainTo' => 'new.com', 'keys' => true]);
$r = ValueReplacer::replace('a:1:{s:15:"https://old.com";a:1:{s:15:"https://old.com";i:1;}}', $withKeys);
check('keys option: keys rewritten too, at every level', $r['value'] === 'a:1:{s:15:"https://new.com";a:1:{s:15:"https://new.com";i:1;}}' && !$r['unsafe'], $r['value']);
check('  asciiOnly keeps the option', $withKeys->asciiOnly()[0]->rewritesKeys());

echo "ValueReplacer: serialized objects (never instantiated)\n";
$obj = 'O:8:"stdClass":1:{s:3:"url";s:15:"https://old.com";}';
$r = $rep($obj);
check('a stdClass: rewritten', $r['value'] === 'O:8:"stdClass":1:{s:3:"url";s:15:"https://new.com";}' && $r['modified'] && !$r['unsafe'], $r['value']);
$evil = 'O:13:"SrdbEvilProbe":2:{s:6:"' . "\0*\0" . 'url";s:15:"https://old.com";s:4:"' . "\0" . 'X' . "\0" . 'y";a:1:{i:0;s:16:"http://old.com/a";}}';
$r = $rep($evil);
check('an unknown class with protected and private properties: rewritten', $r['modified'] && \strpos($r['value'], 's:15:"https://new.com"') !== false && \strpos($r['value'], 's:17:"https://new.com/a"') !== false, \json_encode($r['value']) ?: '');
check('  its class was never loaded', !\class_exists('SrdbEvilProbe', false));
check('  the result reads back', SerializedValue::readsBack($r['value']));
$wakes = 0;
\spl_autoload_register($loader = static function (string $class) use (&$wakes): void {
    $wakes++;
});
$r = $rep('O:9:"SrdbProbe":1:{s:1:"u";s:15:"https://old.com";}');
\spl_autoload_unregister($loader);
check('  no autoloader is ever called', $wakes === 0 && $r['modified'], (string) $wakes);
$r = $rep(\serialize(['a' => new \ArrayObject(['u' => 'https://old.com'])]));
check('an ArrayObject (O: with __serialize): rewritten, never instantiated', $r['modified'] && !$r['unsafe'] && \strpos($r['value'], 's:15:"https://new.com"') !== false, $r['value']);
$payload = 's:15:"https://old.com";';
$custom  = 'a:2:{s:1:"a";C:7:"SrdbOld":' . \strlen($payload) . ':{' . $payload . '}s:1:"b";s:15:"https://old.com";}';
$r = $rep($custom);
check('a C: object (own format): copied, flagged; the rest rewritten', $r['modified'] && $r['unsafe'] && \strpos($r['value'], 's:1:"b";s:15:"https://new.com"') !== false && \strpos($r['value'], 'C:7:"SrdbOld":23:{s:15:"https://old.com";}') !== false, $r['value']);
$r = $rep('a:2:{i:0;s:15:"https://old.com";i:1;R:2;}');
check('a reference (R:) kept', $r['value'] === 'a:2:{i:0;s:15:"https://new.com";i:1;R:2;}', $r['value']);
$r = $rep('a:2:{i:0;O:8:"stdClass":1:{s:1:"u";s:15:"https://old.com";}i:1;r:2;}');
check('an object reference (r:) kept', $r['value'] === 'a:2:{i:0;O:8:"stdClass":1:{s:1:"u";s:15:"https://new.com";}i:1;r:2;}', $r['value']);
if (\PHP_VERSION_ID >= 80100) {
    $enum = 'a:2:{i:0;E:11:"Suit:Hearts";i:1;s:15:"https://old.com";}';
    $r = $rep($enum);
    check('an enum: kept as it is, the rest rewritten', $r['value'] === 'a:2:{i:0;E:11:"Suit:Hearts";i:1;s:15:"https://new.com";}', $r['value']);
}
$deep = \str_repeat('a:1:{i:0;', 600) . 's:15:"https://old.com";' . \str_repeat('}', 600);
$r = $rep($deep);
check('nested deeper than 512: left, flagged', !$r['modified'] && $r['unsafe']);
$r = $rep('a:1:{i:0;s:5:"https://old.com";}');
check('a wrong length: left, flagged', !$r['modified'] && $r['unsafe'] && $r['shape'] === 'serialized-unreadable');
$r = $rep('a:1:{i:0;s:15:"https://old.com";}trailing');
check('trailing bytes: plain text (looks() says no)', $r['shape'] === 'plain');

echo "ValueReplacer: JSON\n";
$json = '{"a":{},"b":[],"id":12345678901234567890,"u":"https:\/\/old.com\/p","t":"x"}';
$r = $rep($json);
check('{} stays {}, the big integer stays as written', $r['value'] === '{"a":{},"b":[],"id":12345678901234567890,"u":"https:\/\/new.com\/p","t":"x"}', $r['value']);
$pretty = "{\n    \"url\": \"https://old.com\",\n    \"n\": 1.50\n}";
$r = $rep($pretty);
check('layout and 1.50 kept', $r['value'] === \str_replace('old.com', 'new.com', $pretty) && $r['shape'] === 'json', $r['value']);
$r = $rep('{"https://old.com":"x"}');
check('the text of a key too (the text route)', $r['value'] === '{"https://new.com":"x"}');
$withSer = \json_encode(['opt' => \serialize(['u' => 'https://old.com'])]);
$r = $rep((string) $withSer);
$d = \json_decode($r['value'], true);
check('serialized in JSON: decoded route, right lengths', \is_array($d) && \unserialize($d['opt']) === ['u' => 'https://new.com'] && !$r['unsafe'], $r['value']);
$prettySer = "{\n  \"opt\": " . \json_encode(\serialize(['u' => 'https://old.com'])) . "\n}";
$r = $rep($prettySer);
check('the same in JSON this PHP cannot rewrite byte for byte: left, flagged', $r['value'] === $prettySer && $r['unsafe'] && $r['shape'] === 'json-unsafe', \json_encode($r) ?: '');
$prettySer4 = \json_encode(['opt' => \serialize(['u' => 'https://old.com'])], \JSON_PRETTY_PRINT);
$r = $rep((string) $prettySer4);
check('pretty-printed as PHP writes it: decoded route works', $r['modified'] && \strpos($r['value'], "\n    ") !== false && !$r['unsafe'], $r['value']);
$r = ValueReplacer::replace('{"n":1,"s":"1"}', new Pairs([['1', '2']]));
check('« 1 » → « 2 »: only the string changes, not the number', $r['value'] === '{"n":1,"s":"2"}', $r['value']);
$r = ValueReplacer::replace('{"":"https://old.com"}', $dom);
check('an empty key', $r['value'] === '{"":"https://new.com"}', $r['value']);

// ---------------------------------------------------------------------------
echo "DomainVariants\n";
$g = DomainVariants::generate('https://www.Old.com/blog', 'new.com');
check('normalized: no scheme, no www, no path, lower case', $g['old'] === 'old.com' && $g['new'] === 'new.com');
check('six pairs, www before apex, http becomes https', \count($g['pairs']) === 6 && $g['pairs'][0] === ['https://www.old.com', 'https://www.new.com'] && $g['pairs'][4] === ['http://old.com', 'https://new.com']);
$g = DomainVariants::generate('old.com', 'new.com', false, 'www');
check('no forced https, forced www', $g['pairs'][1] === ['http://www.old.com', 'http://www.new.com'] && $g['pairs'][3] === ['https://old.com', 'https://www.new.com']);
$g = DomainVariants::generate('site.com', 'site.com', true);
check('same domain, https forced: the http:// pairs only', \count($g['pairs']) === 2 && $g['pairs'][0] === ['http://www.site.com', 'https://www.site.com']);
check('same domain, nothing else: refused, says what to do', \strpos(throws(static function (): void { DomainVariants::generate('site.com', 'site.com', false); }), 'Force HTTPS') !== false);
check('a malformed domain: refused', throws(static function (): void { DomainVariants::generate('bad domain', 'x.com'); }) !== '');
check('a port is kept (localhost:8080)', DomainVariants::generate('localhost:8080', 'new.com')['pairs'][3] === ['https://localhost:8080', 'https://new.com']);
check('an unknown www mode: preserve', DomainVariants::normalizeWwwMode('<x>') === 'preserve' && DomainVariants::normalizeWwwMode('keep') === 'preserve');

// ---------------------------------------------------------------------------
echo "Preview\n";
$pv   = new Preview(40);
$long = \str_repeat('é', 60) . ' https://old.com ' . \str_repeat('è', 60);
[$b, $a] = $pv->pair($long, \str_replace('old.com', 'new.com', $long));
check('centred on the first difference, valid UTF-8', \strpos($b, 'old.com') !== false && \strpos($a, 'new.com') !== false && \preg_match('//u', $b . $a) === 1 && \strpos($b, '…') === 0, $b);
check('both start at the same byte', \substr($b, 0, 10) === \substr($a, 0, 10));
check('cut: never inside a character', Preview::cut('aé', 0, 2, true) === 'a' && Preview::cut('éa', 1, 5, true) === 'éa');
check('latin1 shown as UTF-8', $pv->pair("caf\xe9", 'x', 'latin1')[0] === 'café');
check('commonPrefix', Preview::commonPrefix(\str_repeat('x', 200) . 'a', \str_repeat('x', 200) . 'b') === 200);

// ---------------------------------------------------------------------------
echo "Report\n";
$rr = new Report(2);
for ($i = 0; $i < 3; $i++) {
    $rr->sample('t', 'c', 'id=' . $i, 'plain', 'a', 'b');
}
$rr->count('t', 'read', 10);
$rr->count('t', 'changed', 3);
$rr->unsafe('t', 'c', 'id=1', 'serialized-unreadable');
$other = $rr->blank();
$other->count('123', 'read', 5);
$other->sample('123', 'c', 'id=9', 'plain', 'a', 'b');
$other->warn('w');
$rr->merge($other);
$a = $rr->toArray();
check('samples capped per table', \count($a['samples']->t) === 2);
check('totals', $a['totals'] === ['read' => 15, 'changed' => 3, 'failed' => 0, 'unsafe' => 1]);
$ur = new Report();
$ur->unsafeRows('log', 7);
check('unsafeRows: counted, listed once', $ur->totals()['unsafe'] === 7 && \count($ur->toArray()['unsafe']) === 1 && $ur->toArray()['unsafe'][0]['shape'] === 'no-key');
check('a table named « 123 » survives a merge', $rr->tableStats('123') !== null && $a['warnings'] === ['w']);
check('it encodes as JSON objects', \json_encode($a) !== false && \strpos((string) \json_encode((new Report())->toArray()), '"tables":{}') !== false);

// ---------------------------------------------------------------------------
echo "Database::credentials\n";
$c = Database::credentials(['host' => 'db.example.com:3307', 'user' => 'u', 'name' => 'n']);
check('host:port split', $c['host'] === 'db.example.com' && $c['port'] === 3307);
$c = Database::credentials(['host' => 'localhost:/var/lib/mysql/mysql.sock']);
check('host:/socket split', $c['host'] === 'localhost' && $c['socket'] === '/var/lib/mysql/mysql.sock');
$c = Database::credentials(['host' => '[::1]:3308']);
check('[IPv6]:port split', $c['host'] === '::1' && $c['port'] === 3308);
check('empty host: localhost', Database::credentials([])['host'] === 'localhost');
check('« ; » in a name: refused (PDO DSN)', throws(static function (): void { Database::credentials(['name' => 'a;b']); }) !== '');
check('a line break in the user: refused', throws(static function (): void { Database::credentials(['user' => "a\nb"]); }) !== '');
check('quote doubles a backtick', Database::quote('a`b') === '`a``b`');
check('length: characters of a UTF-8 varchar', Database::length('café', ['mode' => 'text', 'charset' => 'utf8mb4', 'limitUnit' => 'chars']) === 4);
check('length: bytes of a text column', Database::length('café', ['mode' => 'text', 'charset' => 'utf8mb4', 'limitUnit' => 'bytes']) === 5);
check('length: a latin1 varchar read as bytes', Database::length("caf\xe9", ['mode' => 'bytes', 'charset' => 'latin1', 'limitUnit' => 'chars']) === 4);
check('length: sjis read as bytes cannot be told', Database::length('x', ['mode' => 'bytes', 'charset' => 'sjis', 'limitUnit' => 'chars']) === null);
check('mode', Database::mode('utf8mb4') === 'text' && Database::mode('latin1') === 'bytes' && Database::mode('utf16') === 'none');
check('connect: unknown driver refused', \strpos(throws(static function (): void { Database::connect([], 'oracle'); }), 'Unknown driver') !== false);

// ---------------------------------------------------------------------------
echo "SearchReplace helpers\n";
check('columnList from text', SearchReplace::columnList('guid, WP_posts.Post_Content  x') === ['guid', 'wp_posts.post_content', 'x']);
check('describeKey: cut, and binary in hex', SearchReplace::describeKey(['id' => '42', 'k' => "\xff\xfe"]) === 'id=42, k=0xfffe');

// ---------------------------------------------------------------------------
echo "Cli\n";
$x = Cli::parse(['-h', 'db', '-n', 'wp', '-u', 'me', '-s', 'a', '-r', 'b', '--search=c', '--replace=', '--run', '-x', 'guid']);
check('short and long options, pairs in order, an empty replacement', $x['errors'] === [] && $x['pairs'] === [['a', 'b'], ['c', '']] && $x['options']['host'] === 'db' && $x['options']['exclude-columns'] === 'guid' && $x['options']['run'] === true, \json_encode($x) ?: '');
$x = Cli::parse(['--search=a', '--search=b', '--replace=c']);
check('a search without its replace: said', \count($x['errors']) === 1 && \strpos($x['errors'][0], '« a »') !== false, \json_encode($x['errors']) ?: '');
$x = Cli::parse(['--replace=c']);
check('a replace before any search: said', $x['errors'] !== []);
$x = Cli::parse(['--nope', 'stray', '--run=1', '--name']);
check('unknown, stray, a flag with a value, a missing value', \count($x['errors']) === 4, \json_encode($x['errors']) ?: '');
$x = Cli::parse(['-pse=cret', '-psecret']);
check('-pVALUE', $x['options']['pass'] === 'secret');
$errors = [];
$plan   = Cli::plan(['wp_options', 'wp_posts', 'wp_2_posts', 'other'], 'wp_*posts, other', 'wp_2_*', $errors);
check('plan: wildcards, exclusions, the database\'s order', $plan === ['wp_posts', 'other'] && $errors === [], \json_encode($plan) ?: '');
$errors = [];
Cli::plan(['a'], 'missing', '', $errors);
check('plan: a name that matches nothing is said', \count($errors) === 1);
$out = \fopen('php://memory', 'w+b');
$err = \fopen('php://memory', 'w+b');
$in  = \fopen('php://memory', 'rb');
$code = (new Cli($out, $err, $in))->run(['--search=a']);
\rewind($err);
check('run: bad arguments exit 1 and say why', $code === Cli::EXIT_USAGE && \strpos((string) \stream_get_contents($err), 'no --replace') !== false);
$code = (new Cli($out, $err, $in))->run(['--version']);
\rewind($out);
check('run: --version', $code === 0 && \strpos((string) \stream_get_contents($out), SearchReplace::VERSION) !== false);
$code = (new Cli($out, $err, $in))->run(['--regex', '--search=/(x/', '--replace=y', '--name=x']);
check('run: a bad pattern is refused before connecting', $code === Cli::EXIT_USAGE);

// ---------------------------------------------------------------------------
echo "WebApp\n";
$_SERVER['REQUEST_METHOD'] = 'POST';
$app = new WebApp(__FILE__, false);
\ob_start();
$app->handleAjax();
$json = (string) \ob_get_clean();
$ans  = \json_decode($json, true);
check('a call without X-SRDB is refused', \is_array($ans) && $ans['ok'] === false && \strpos($ans['error'], 'Refused') !== false, $json);
$_SERVER['HTTP_X_SRDB'] = '1';
\ob_start();
$app->handleAjax();
$ans = \json_decode((string) \ob_get_clean(), true);
check('a call without a body says so', \is_array($ans) && $ans['ok'] === false && \strpos($ans['error'], 'could not be read') !== false);
$env = $app->environment();
check('environment: name, version, drivers, reasons', $env['version'] === SearchReplace::VERSION && \is_array($env['drivers']) && isset($env['reasons']['no_primary_key']));

echo "\n" . ($fails === 0 ? "ALL $count CHECKS PASSED" : "$fails OF $count CHECKS FAILED") . ' (PHP ' . \PHP_VERSION . ")\n";
exit($fails === 0 ? 0 : 1);
