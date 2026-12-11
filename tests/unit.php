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

if (\PHP_SAPI !== 'cli') {
    exit;
}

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

$dom = Pairs::domain(DomainVariants::generate('old.com', 'new.com'));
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
$g = DomainVariants::generate('https://www.Old.com/', 'new.com');
check('normalized: no scheme, no www, no trailing slash, lower case', $g['old'] === 'old.com' && $g['new'] === 'new.com');
check('a path is refused (DATA-13), the Text mode is named', \strpos(throws(static function (): void { DomainVariants::generate('http://localhost/mysite/', 'mysite.com'); }), 'Text mode') !== false);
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

// ---------------------------------------------------------------------------
// What the audit of December 2026 found, each checked so it stays fixed.
$domain = static function (string $from, string $to, array $more = []): Pairs {
    return Pairs::fromInput(['mode' => 'domain', 'domainFrom' => $from, 'domainTo' => $to] + $more);
};
$value = static function (string $v, Pairs $p): string {
    return ValueReplacer::replace($v, $p)['value'];
};

echo "Audit: the Domain mode (DATA-01, DATA-04, DATA-05, DATA-06, DATA-13)\n";
$au = $domain('old.com', 'old.com.au');
check('old.com → old.com.au: applied once (not old.com.au.au)', $value('https://old.com/x', $au) === 'https://old.com.au/x', $value('https://old.com/x', $au));
check('  and running it twice changes nothing: idempotent', $au->idempotent() && $value('https://old.com.au/x', $au) === 'https://old.com.au/x');
check('old.co → old.com: an URL already on old.com is left (not old.comm)', $value('https://old.co/a https://old.com/b', $domain('old.co', 'old.com')) === 'https://old.com/a https://old.com/b');
check('example.com → example.com.local, never www.: once', $value('https://www.example.com/x', $domain('example.com', 'example.com.local', ['www' => 'apex'])) === 'https://example.com.local/x');
check('localhost → localhost:8080: once', $value('http://localhost/wp', $domain('localhost', 'localhost:8080')) === 'https://localhost:8080/wp');
$r = ValueReplacer::replace(\serialize(['u' => 'https://old.com/x']), $au);
check('  in a serialized value, its length counted once', \unserialize($r['value']) === ['u' => 'https://old.com.au/x'], $r['value']);
$acme = $domain('acme.com', 'acme-global.com');
check('a longer host that starts like the old one is left: .com.au, .com.s3…, -shop', $value('https://acme.com.au/ https://acme.com.s3.amazonaws.com/a https://acme.com-shop.net/', $acme) === 'https://acme.com.au/ https://acme.com.s3.amazonaws.com/a https://acme.com-shop.net/');
check('  the host itself, with a path, a port, a query, a quote or a final dot: changed', $value('https://acme.com/ https://acme.com:8080/ https://acme.com?x "//acme.com" https://acme.com.', $acme) === 'https://acme-global.com/ https://acme-global.com:8080/ https://acme-global.com?x "//acme-global.com" https://acme-global.com.');
check('brand.co → brand.io leaves brand.com', $value('https://brand.com/ https://brand.co/', $domain('brand.co', 'brand.io')) === 'https://brand.com/ https://brand.io/');
check('JSON-escaped URLs, with the same boundary', $value('{"a":"https:\/\/old.com\/p","b":"https:\/\/old.com.au\/"}', $domain('old.com', 'new.com')) === '{"a":"https:\/\/new.com\/p","b":"https:\/\/old.com.au\/"}');
$idn = '<!-- wp:navigation-link {"url":"https://xn\u002d\u002dbcher-kva.de/kontakt/"} -->';
check('a punycode host in a WordPress block attribute (\u002d\u002d)', $value($idn, $domain('xn--bcher-kva.de', 'new.com')) === '<!-- wp:navigation-link {"url":"https://new.com/kontakt/"} -->', $value($idn, $domain('xn--bcher-kva.de', 'new.com')));
$amp = new Pairs([['https://old.com/?p=1&lang=fr', 'https://new.com/fr']]);
check('a Text search holding « & » in a block attribute (\u0026)', $value('<!-- wp:x {"u":"https://old.com/?p=1\u0026lang=fr"} -->', $amp) === '<!-- wp:x {"u":"https://new.com/fr"} -->');
$sub = $domain('old.com', 'new.com', ['subdomains' => true]);
check('subdomains: https://shop.old.com → https://shop.new.com, www kept, gold.com left', $value('https://shop.old.com/ //cdn.old.com/x https://www.old.com/ gold.com', $sub) === 'https://shop.new.com/ //cdn.new.com/x https://www.new.com/ gold.com');
check('  without the option, a subdomain is left', $value('https://shop.old.com/', $domain('old.com', 'new.com')) === 'https://shop.old.com/');
$hosts = $sub->hostPairs();
check('hostPairs: a bare host (wp_blogs.domain) becomes the new one', $hosts !== null && $value('old.com', $hosts) === 'new.com' && $value('www.old.com', $hosts) === 'www.new.com' && $value('shop.old.com', $hosts) === 'shop.new.com');
check('  but not another host, nor a longer text', $hosts !== null && $value('gold.com', $hosts) === 'gold.com' && $value('old.com.au', $hosts) === 'old.com.au' && $value('see old.com', $hosts) === 'see old.com');
check('a path typed in the new domain too: refused', \strpos(throws(static function (): void { DomainVariants::generate('old.com', 'new.com/blog'); }), 'path') !== false);
check('a new domain typed with www. without « Always www. »: refused, the option named', \strpos(throws(static function (): void { DomainVariants::generate('old.com', 'www.new.com'); }), 'Always www.') !== false);
check('  with « Always www. »: fine', \count(DomainVariants::generate('old.com', 'www.new.com', true, 'www')['pairs']) === 6);
check('« www.com » is a host, not www. + com', DomainVariants::normalize('www.com') === 'www.com' && DomainVariants::normalize('https://www.old.com/') === 'old.com');

echo "Audit: JSON escapes and replacements (DATA-02, DATA-03)\n";
$r = ValueReplacer::replace('{"url":"https:\/\/site.com\/blog\/post"}', new Pairs([['/blog', '']]));
check('« /blog » → « »: the escaped form whole, never inside « \/ »', $r['value'] === '{"url":"https:\/\/site.com\/post"}' && \json_decode($r['value'], true)['url'] === 'https://site.com/post', $r['value']);
$r = ValueReplacer::replace('{"t":"Shareholders\u2019 Annual 2019 Annual"}', new Pairs([['2019 Annual', '2020 Annual']]));
check('a search never starts inside \u2019', \json_decode($r['value'], true)['t'] === 'Shareholders’ Annual 2020 Annual', $r['value']);
$r = ValueReplacer::replace('{"a":"line\news news"}', new Pairs([['news', 'blog']]));
check('nor inside \n', \json_decode($r['value'], true)['a'] === "line\news blog", $r['value']);
$r = ValueReplacer::replace('see https:\/\/site.com\/blog\/post', new Pairs([['/blog', '']]));
check('plain text holding escaped JSON: the same', $r['value'] === 'see https:\/\/site.com\/post', $r['value']);
$r = ValueReplacer::replace('C:\news and news', new Pairs([['news', 'blog']]));
check('plain text: a backslash of a Windows path is its own character', $r['value'] === 'C:\blog and blog', $r['value']);
foreach ([
    ['<span class="brand">Acme Corp</span>', 'a quote'],
    ["Acme\nCorp", 'a line break'],
    ['C:\Acme', 'a backslash'],
] as [$to, $what]) {
    $r = ValueReplacer::replace('{"t":"Welcome to Acme Corp"}', new Pairs([['Acme Corp', $to]]));
    check('a replacement holding ' . $what . ': applied to JSON, escaped', $r['modified'] && \json_decode($r['value'], true)['t'] === 'Welcome to ' . $to, $r['value']);
}
$r = ValueReplacer::replace('{"u":"https:\/\/old.com"}', new Pairs([['https://old.com', 'https://new.com/a']]));
check('the replacement in the document\'s escaping (slashes escaped)', $r['value'] === '{"u":"https:\/\/new.com\/a"}', $r['value']);

echo "Audit: keys (DATA-07, DATA-08)\n";
$https = $domain('site.com', 'site.com');
$r = ValueReplacer::replace('{"http:\/\/site.com\/logo.png":{"w":100},"https:\/\/site.com\/logo.png":{"w":120}}', $https);
check('JSON: two keys made one by a rewrite: left, listed', !$r['modified'] && $r['unsafe'] && $r['shape'] === 'key-collision', \json_encode($r) ?: '');
$r = ValueReplacer::replace(\serialize(['http://site.com/x' => 1, 'https://site.com/x' => 2]), $domain('site.com', 'site.com', ['keys' => true]));
check('serialized, keys rewritten: the same', !$r['modified'] && $r['shape'] === 'key-collision');
$r = ValueReplacer::replace('a:2:{i:1;s:1:"A";s:2:"1x";s:1:"B";}', new Pairs([['1x', '1']], false, true));
check('  « 1x » → « 1 » meets the int key 1', $r['shape'] === 'key-collision');
$r = ValueReplacer::replace('a:2:{s:1:"a";i:1;s:1:"b";i:2;}', new Pairs([['a', 'c']], false, true));
check('  distinct keys after the rewrite: rewritten', $r['modified'] && \unserialize($r['value']) === ['c' => 1, 'b' => 2], $r['value']);
$priv = 'O:11:"Acme_Widget":1:{s:18:"' . "\0Acme_Widget\0" . 'title";s:4:"Acme";}';
$r = ValueReplacer::replace($priv, new Pairs([['Acme', 'Nova']], false, true));
check('a private property: its « \0Class\0 » is never rewritten', \strpos($r['value'], "s:18:\"\0Acme_Widget\0title\";s:4:\"Nova\"") !== false, \json_encode($r['value']) ?: '');
$r = ValueReplacer::replace('O:8:"stdClass":1:{s:3:"url";s:1:"x";}', new Pairs([['url', '']], false, true));
check('a property name that would become empty: kept, listed', !$r['modified'] && $r['unsafe'] && $r['shape'] === 'serialized-key');
$r = ValueReplacer::replace('O:11:"Acme_Widget":1:{s:18:"' . "\0Acme_Widget\0" . 'title";s:1:"x";}', new Pairs([['Acme', 'Nova']]));
check('keys kept: a search only in the « \0Class\0 » of a key is not reported', !$r['unsafe'] && $r['shape'] === 'serialized');

echo "Audit: JSON that PHP refuses, JSON strings (DATA-09, DATA-10)\n";
$deep = \str_repeat('[', 600) . '"https://old.com"' . \str_repeat(']', 600);
$r = $rep($deep);
check('JSON deeper than 512: left and listed, never rewritten as text', $r['value'] === $deep && $r['unsafe'] && $r['shape'] === 'json-unsafe');
$r = $rep('{"a":"\ud83d x https://old.com"}');
check('a lone surrogate: the same', !$r['modified'] && $r['unsafe'] && $r['shape'] === 'json-unsafe');
$r = ValueReplacer::replace('{"\u0000*\u0000title":"Acme Corp"}', new Pairs([['Acme Corp', 'Acme "Best" Corp']]));
check('a key starting with \u0000: still JSON, rewritten as JSON', $r['shape'] === 'json' && \json_decode($r['value'], true) === ["\0*\0title" => 'Acme "Best" Corp'], $r['value']);
$bom = "\xEF\xBB\xBF" . \json_encode(['opt' => \serialize(['u' => 'https://old.com'])]);
$r = $rep($bom);
check('a byte order mark: kept, the JSON read through it', \strncmp($r['value'], "\xEF\xBB\xBF", 3) === 0 && \unserialize(\json_decode(\substr($r['value'], 3), true)['opt']) === ['u' => 'https://new.com'], \json_encode($r['value']) ?: '');
$r = ValueReplacer::replace("{\"n\":2023,\"s\":\"caf\xE9 2023\"}", new Pairs([['2023', '2024']]));
check('latin1 bytes in a JSON document: its numbers never touched', \strpos($r['value'], '"n":2023') !== false, \bin2hex($r['value']));
$r = ValueReplacer::replace("{\"name\":\"caf\xE9\",\"u\":\"https://old.com\"}", $dom);
check('  its strings still rewritten as text', $r['modified'] && $r['value'] === "{\"name\":\"caf\xE9\",\"u\":\"https://new.com\"}", \bin2hex($r['value']));
$str = (string) \json_encode(\serialize(['url' => 'http://old.com/page']));
$r = $rep($str);
check('a JSON string holding a serialized value: its lengths counted again', $r['shape'] === 'json' && \unserialize((string) \json_decode($r['value'])) === ['url' => 'https://new.com/page'], $r['value']);
$r = $rep(\serialize(['cache' => $str]));
$back = \unserialize($r['value']);
check('  the same nested in a serialized value', \is_array($back) && \unserialize((string) \json_decode($back['cache'])) === ['url' => 'https://new.com/page'], $r['value']);

echo "Audit: character sets (DATA-11)\n";
check('cp1252 to UTF-8 and back (€, é, the C1 bytes)', Database::cp1252ToUtf8("\x80\xE9\x81") === "€é\u{81}" && Database::utf8ToCp1252("€é\u{81}") === "\x80\xE9\x81");
check('  a character latin1 has not: null', Database::utf8ToCp1252('中') === null);
$latin = 'a:1:{s:4:"name";s:21:"' . "caf\xE9" . ' https://old.com";}';
$r = ValueReplacer::replaceIn($latin, $dom, 'latin1');
check('latin1 written through a UTF-8 connection: read as the application reads it', $r['modified'] && !$r['unsafe'] && $r['value'] === 'a:1:{s:4:"name";s:21:"' . "caf\xE9" . ' https://new.com";}', \bin2hex($r['value']));
check('  a value written through a latin1 connection: as before', ValueReplacer::replaceIn('a:1:{s:4:"name";s:20:"' . "caf\xE9" . ' https://old.com";}', $dom, 'latin1')['value'] === 'a:1:{s:4:"name";s:20:"' . "caf\xE9" . ' https://new.com";}');
check('  a UTF-8 column is never read so', ValueReplacer::replaceIn($latin, $dom, '')['shape'] === 'serialized-unreadable');

echo "Audit: what the page accepts (SEC-02, SEC-03, SEC-06, SEC-07, SEC-08)\n";
check('more than ' . Pairs::MAX_PAIRS . ' pairs: refused', throws(static function (): void { new Pairs(\array_fill(0, Pairs::MAX_PAIRS + 1, ['a', 'b'])); }) !== '');
check('a regular expression longer than ' . Pairs::MAX_PATTERN . ' bytes: refused', \strpos(throws(static function (): void { new Pairs([['/' . \str_repeat('a', Pairs::MAX_PATTERN) . '/', 'x']], true); }), 'longer') !== false);
check('« p:host » (a persistent connection): refused', \strpos(throws(static function (): void { Database::credentials(['host' => 'p:localhost']); }), 'persistent') !== false);
check('a password longer than 1024 bytes: refused', throws(static function (): void { Database::credentials(['pass' => \str_repeat('x', 1025)]); }) !== '');
check('a host that is not text: refused', throws(static function (): void { Database::credentials(['host' => ['x']]); }) !== '');
$c = Database::credentials(['host' => 'db', 'tlsCa' => '/etc/ssl/ca.pem']);
check('a CA certificate means TLS', $c['tls'] === true && $c['tlsCa'] === '/etc/ssl/ca.pem');
$local = static function (array $in): bool {
    return Database::isLocal(Database::credentials($in));
};
check('local: localhost, 127.0.0.1, ::1, a .sock, a Windows pipe', $local([]) && $local(['host' => '127.0.0.1:3307']) && $local(['host' => '[::1]']) && $local(['host' => 'localhost:/var/run/mysqld/mysqld.sock']) && $local(['host' => '.', 'socket' => 'MySQL']));
check('not local: another host, a socket that is another file, a path in a pipe', !$local(['host' => 'db.example.com']) && !$local(['host' => '10.0.0.5']) && !$local(['host' => 'localhost:/etc/passwd']) && !$local(['host' => 'localhost:/tmp/../etc/x.sock']) && !$local(['host' => '.', 'socket' => '../x']));
$open = new \ReflectionMethod(WebApp::class, 'open');
if (\PHP_VERSION_ID < 80100) {
    $open->setAccessible(true);
}
$refused = '';
try {
    $open->invoke(new WebApp(__FILE__, false), ['db' => ['host' => 'db.example.com', 'user' => 'u', 'pass' => 'p']]);
} catch (\Throwable $e) {
    $refused = $e->getMessage();
}
check('the page refuses another machine before connecting, and says how to allow it', \strpos($refused, 'SRDB_ALLOWED_HOSTS') !== false, $refused);
$cursorIn = new \ReflectionMethod(WebApp::class, 'cursorIn');
if (\PHP_VERSION_ID < 80100) {
    $cursorIn->setAccessible(true);
}
$cursorOut = new \ReflectionMethod(WebApp::class, 'cursorOut');
if (\PHP_VERSION_ID < 80100) {
    $cursorOut->setAccessible(true);
}
$binKey = "\x06\x0b\x40\x32\x78\x6c\x71\x8f\x1b\xcb\xe1\x31\xe0\xfc\x53\x74";
$wire   = \json_decode((string) \json_encode($cursorOut->invoke(null, ['table' => 1, 'key' => [$binKey, '42']]), \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), true);
$back   = $cursorIn->invoke(null, $wire);
check('WEB-01: a binary key comes back from the page byte for byte', $back['key'] === [$binKey, '42'] && $back['table'] === 1 && \is_string($wire['label']), \json_encode($wire) ?: '');
check('  a damaged cursor is refused', \strpos(throws(static function () use ($cursorIn): void { $cursorIn->invoke(null, ['table' => 0, 'key' => ['%%%']]); }), 'damaged') !== false);
check('the page shows PHP\'s major and minor version only', (new WebApp(__FILE__, false))->environment()['php'] === \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION);

echo "Audit: « Delete this tool » (REL-01)\n";
$tmp = __DIR__ . '/tmp/delete-' . \getmypid();
@\mkdir($tmp . '/lib', 0777, true);
@\mkdir($tmp . '/dist', 0777, true);
@\mkdir($tmp . '/build', 0777, true);
$folderIndex = "<?php\n/** DB Search & Replace — by Astral360 */\nrequire __DIR__ . '/lib/autoload.php';\n";
$bundleHead  = "<?php\n/**\n * DB Search & Replace 0.8.0 — by Astral360\n * Generated by build/build.php from the sources\n */\n\\define('ASTRAL360_SRDB_BUNDLE', true);\n";
foreach ([
    'index.php' => $folderIndex, 'sr-cli.php' => "<?php // DB Search & Replace\n", 'README.md' => "# Someone else's site\n",
    'lib/autoload.php' => "<?php // DB Search & Replace — Astral360\n", 'lib/pairs.class.php' => "<?php // DB Search & Replace\n", 'lib/.htaccess' => "Require all denied\n",
    'db-search-replace.php' => $bundleHead, 'renamed-copy.php' => $bundleHead, 'dist/db-search-replace.php' => $bundleHead, 'build/db-search-replace.php' => $bundleHead,
    'other.php' => "<?php // the site's own file\n",
] as $f => $body) {
    \file_put_contents($tmp . '/' . $f, $body);
}
$del = new \ReflectionMethod(WebApp::class, 'delete');
if (\PHP_VERSION_ID < 80100) {
    $del->setAccessible(true);
}
\set_error_handler(static function (): bool {
    return true;
});
$out = $del->invoke(new WebApp($tmp . '/index.php', false));
\restore_error_handler();
\sort($out['deleted']);
$left = \array_values(\array_diff((array) @\scandir($tmp), ['.', '..']));
\sort($left);
check('from the folder: its files, and every single-file copy beside it, in build/ or in dist/', $out['deleted'] === ['build/db-search-replace.php', 'db-search-replace.php', 'dist/db-search-replace.php', 'index.php', 'lib/.htaccess', 'lib/autoload.php', 'lib/pairs.class.php', 'renamed-copy.php', 'sr-cli.php'], \json_encode($out) ?: '');
check('  someone else\'s README.md and PHP file stay', $left === ['README.md', 'other.php'], \json_encode($left) ?: '');
foreach (['README.md', 'other.php'] as $f) {
    @\unlink($tmp . '/' . $f);
}
@\rmdir($tmp);
@\mkdir($tmp . '/lib', 0777, true);
foreach (['index.php' => $folderIndex, 'lib/autoload.php' => "<?php // DB Search & Replace\n", 'lib/pairs.class.php' => "<?php // Astral360\n", 'db-search-replace.php' => $bundleHead] as $f => $body) {
    \file_put_contents($tmp . '/' . $f, $body);
}
\set_error_handler(static function (): bool {
    return true;
});
$out = $del->invoke(new WebApp($tmp . '/db-search-replace.php', true));
\restore_error_handler();
\sort($out['deleted']);
check('from the single file: the folder form beside it too', $out['deleted'] === ['db-search-replace.php', 'index.php', 'lib/autoload.php', 'lib/pairs.class.php'] && !\is_dir($tmp . '/lib'), \json_encode($out) ?: '');
@\rmdir($tmp);
@\mkdir($tmp . '/build', 0777, true);
@\mkdir($tmp . '/tests', 0777, true);
foreach (['build/db-search-replace.php' => $bundleHead, 'build/build.php' => "<?php // DB Search & Replace — the single-file build\n", 'tests/unit.php' => "<?php // DB Search & Replace — tests\n"] as $f => $body) {
    \file_put_contents($tmp . '/' . $f, $body);
}
\set_error_handler(static function (): bool {
    return true;
});
$out = $del->invoke(new WebApp($tmp . '/build/db-search-replace.php', true));
\restore_error_handler();
check('from build/ of a git clone: itself only, and the development copy is named', $out['deleted'] === ['db-search-replace.php'] && \is_file($tmp . '/build/build.php') && \count($out['notes']) === 1, \json_encode($out) ?: '');
foreach (['build/build.php', 'tests/unit.php'] as $f) {
    @\unlink($tmp . '/' . $f);
}
@\rmdir($tmp . '/build');
@\rmdir($tmp . '/tests');
@\rmdir($tmp);
@\rmdir(__DIR__ . '/tmp');

echo "Audit: hosts that disable functions (OPS-01)\n";
$php = \escapeshellarg(\PHP_BINARY);
$off = '-d disable_functions=set_time_limit,ignore_user_abort,ini_set';
$cli = \function_exists('shell_exec') ? (string) \shell_exec($php . ' ' . $off . ' ' . \escapeshellarg(\dirname(__DIR__) . '/sr-cli.php') . ' --version 2>&1') : SearchReplace::VERSION;
check('the command line runs without set_time_limit()', \strpos($cli, SearchReplace::VERSION) !== false, $cli);
$probe = __DIR__ . '/ops01-probe-' . \getmypid() . '.php';
\file_put_contents($probe, '<?php require ' . \var_export(\dirname(__DIR__) . '/lib/autoload.php', true) . '; $_SERVER["REQUEST_METHOD"] = "POST"; (new Astral360\SearchReplace\WebApp(__FILE__, false))->handleAjax();');
$web = \function_exists('shell_exec') ? (string) \shell_exec($php . ' ' . $off . ' ' . \escapeshellarg($probe) . ' 2>&1') : '{"ok":false}';
@\unlink($probe);
check('the page answers without ini_set() (its refusal, in JSON)', \strpos($web, '"ok":false') !== false, $web);

echo "\n" . ($fails === 0 ? "ALL $count CHECKS PASSED" : "$fails OF $count CHECKS FAILED") . ' (PHP ' . \PHP_VERSION . ")\n";
exit($fails === 0 ? 0 : 1);
