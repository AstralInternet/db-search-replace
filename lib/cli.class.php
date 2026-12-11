<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * The command line: php sr-cli.php --help. A DRY RUN unless --run is given.
 * The short options of interconnectit's srdb.cli.php are understood
 * (-h host, -n name, -u user, -p pass, -s search, -r replace, -t tables,
 * -i include columns, -x exclude columns, -z dry run), but this tool never
 * writes without --run.
 *
 * Exit codes: 0 done, 1 bad arguments, 2 cannot connect, 3 rows refused by
 * MySQL, 4 the run was stopped by an error.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class Cli
{
    public const EXIT_OK      = 0;
    public const EXIT_USAGE   = 1;
    public const EXIT_CONNECT = 2;
    public const EXIT_FAILED  = 3;
    public const EXIT_STOPPED = 4;

    /** Options that take a value. */
    private const VALUE_OPTIONS = [
        'host', 'port', 'socket', 'user', 'pass', 'name', 'driver',
        'search', 'replace', 'domain-from', 'domain-to', 'www',
        'tables', 'exclude-tables', 'include-columns', 'exclude-columns',
        'page-size', 'samples', 'tls-ca',
    ];

    /** Options that take none. */
    private const FLAGS = [
        'run', 'dry-run', 'regex', 'keys', 'keep-http', 'subdomains', 'include-binary', 'list-tables', 'tls',
        'json', 'quiet', 'help', 'version',
    ];

    /** Other names of the options (interconnectit's among them). */
    private const ALIASES = [
        'h' => 'host', 'P' => 'port', 'n' => 'name', 'u' => 'user', 'p' => 'pass', 's' => 'search', 'r' => 'replace',
        't' => 'tables', 'i' => 'include-columns', 'x' => 'exclude-columns', 'z' => 'dry-run', '?' => 'help',
        'v' => 'version', 'password' => 'pass', 'database' => 'name', 'db' => 'name',
        'include-cols' => 'include-columns', 'exclude-cols' => 'exclude-columns',
    ];

    /** @var resource */
    private $out;

    /** @var resource */
    private $err;

    /** @var resource */
    private $in;

    /** The table the progress line is about, '' when none is shown. */
    private string $progressTable = '';

    /**
     * @param resource $out
     * @param resource $err
     * @param resource $in
     */
    public function __construct($out, $err, $in)
    {
        $this->out = $out;
        $this->err = $err;
        $this->in  = $in;
    }

    /**
     * Run the command line; the exit code.
     *
     * @param array<int, string> $argv as PHP gives it (the script's name first)
     */
    public static function main(array $argv): int
    {
        // A host may disable it: since PHP 8 a disabled function does not exist.
        if (\function_exists('set_time_limit')) {
            @\set_time_limit(0);
        }
        $cli = new self(\fopen('php://stdout', 'wb'), \fopen('php://stderr', 'wb'), \fopen('php://stdin', 'rb'));
        return $cli->run(\array_slice($argv, 1));
    }

    /**
     * The arguments read: options, the pairs in their order, and what is wrong.
     *
     * @param array<int, string> $args
     * @return array{options: array<string, string|true>, pairs: array<int, array{0: string, 1: ?string}>, errors: string[]}
     */
    public static function parse(array $args): array
    {
        $opts   = [];
        $pairs  = [];
        $errors = [];
        $args   = \array_values($args);
        $count  = \count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string) $args[$i];
            if (\strncmp($a, '--', 2) === 0 && \strlen($a) > 2) {
                $name  = \substr($a, 2);
                $value = null;
                $eq    = \strpos($name, '=');
                if ($eq !== false) {
                    $value = \substr($name, $eq + 1);
                    $name  = \substr($name, 0, $eq);
                }
            } elseif (\strlen($a) > 1 && $a[0] === '-') {
                $name  = $a[1];
                $value = \strlen($a) > 2 ? \ltrim(\substr($a, 2), '=') : null;
            } else {
                $errors[] = 'Unexpected argument « ' . $a . ' ».';
                continue;
            }
            $name = self::ALIASES[$name] ?? $name;

            if (\in_array($name, self::FLAGS, true)) {
                if ($value !== null) {
                    $errors[] = '--' . $name . ' takes no value.';
                }
                $opts[$name] = true;
                continue;
            }
            if (!\in_array($name, self::VALUE_OPTIONS, true)) {
                $errors[] = 'Unknown option « ' . $a . ' ».';
                continue;
            }
            if ($value === null) {
                if ($i + 1 >= $count) {
                    $errors[] = '--' . $name . ' needs a value.';
                    continue;
                }
                $value = (string) $args[++$i];
            }
            if ($name === 'search') {
                $pairs[] = [$value, null];
            } elseif ($name === 'replace') {
                $last = \count($pairs) - 1;
                if ($last < 0 || $pairs[$last][1] !== null) {
                    $errors[] = 'Each --replace comes after its --search.';
                } else {
                    $pairs[$last][1] = $value;
                }
            } else {
                $opts[$name] = $value;
            }
        }
        foreach ($pairs as $p) {
            if ($p[1] === null) {
                $errors[] = 'The search « ' . $p[0] . ' » has no --replace (use --replace= to delete it).';
            }
        }
        return ['options' => $opts, 'pairs' => $pairs, 'errors' => $errors];
    }

    /**
     * @param array<int, string> $args
     */
    public function run(array $args): int
    {
        $p = self::parse($args);
        $o = $p['options'];
        if (isset($o['help'])) {
            $this->say(self::usage());
            return self::EXIT_OK;
        }
        if (isset($o['version'])) {
            $this->say(SearchReplace::NAME . ' ' . SearchReplace::VERSION . ' (PHP ' . \PHP_VERSION . ')');
            return self::EXIT_OK;
        }
        $domain = isset($o['domain-from']) || isset($o['domain-to']);
        if ($domain && $p['pairs'] !== []) {
            $p['errors'][] = 'Use either --search/--replace or --domain-from/--domain-to, not both.';
        }
        if (!isset($o['list-tables']) && !$domain && $p['pairs'] === []) {
            $p['errors'][] = 'Nothing to search for: give --search and --replace, or --domain-from and --domain-to.';
        }
        if (isset($o['run'], $o['dry-run'])) {
            $p['errors'][] = '--run and --dry-run contradict each other.';
        }
        if ($p['errors'] !== []) {
            foreach ($p['errors'] as $e) {
                $this->warn($e);
            }
            $this->warn('Run with --help for the options.');
            return self::EXIT_USAGE;
        }

        // What to search for, checked before connecting.
        try {
            $pairs = isset($o['list-tables']) ? null : Pairs::fromInput($domain
                ? [
                    'mode'       => 'domain',
                    'domainFrom' => (string) ($o['domain-from'] ?? ''),
                    'domainTo'   => (string) ($o['domain-to'] ?? ''),
                    'https'      => !isset($o['keep-http']),
                    'www'        => (string) ($o['www'] ?? DomainVariants::WWW_PRESERVE),
                    'subdomains' => isset($o['subdomains']),
                    'keys'       => isset($o['keys']),
                ]
                : ['mode' => 'text', 'pairs' => $p['pairs'], 'regex' => isset($o['regex']), 'keys' => isset($o['keys'])]);
        } catch (\InvalidArgumentException $e) {
            $this->warn($e->getMessage());
            return self::EXIT_USAGE;
        }

        $pass = $o['pass'] ?? \getenv('SRDB_PASS');
        if (!\is_string($pass)) {
            $pass = $this->askPassword();
        }
        try {
            $db = Database::connect([
                'host'   => (string) ($o['host'] ?? 'localhost'),
                'port'   => (int) ($o['port'] ?? 0),
                'socket' => (string) ($o['socket'] ?? ''),
                'user'   => (string) ($o['user'] ?? ''),
                'pass'   => $pass,
                'name'   => (string) ($o['name'] ?? ''),
                'tls'    => isset($o['tls']) || isset($o['tls-ca']),
                'tlsCa'  => (string) ($o['tls-ca'] ?? ''),
            ], (string) ($o['driver'] ?? 'auto'), 10);
        } catch (DbException $e) {
            $this->warn('Cannot connect: ' . $e->getMessage());
            return self::EXIT_CONNECT;
        } catch (\InvalidArgumentException $e) {
            $this->warn($e->getMessage());
            return self::EXIT_USAGE;
        }

        try {
            return $this->work($db, $o, $pairs);
        } finally {
            $db->close();
        }
    }

    /**
     * Everything after the connection.
     *
     * @param array<string, string|true> $o
     */
    private function work(Connector $db, array $o, ?Pairs $pairs): int
    {
        $schema = new Database($db);
        if ($schema->name() === '') {
            $list = $schema->databases();
            $this->warn('Give the database with --name.' . ($list !== [] ? ' This user can see: ' . \implode(', ', $list) . '.' : ''));
            return self::EXIT_USAGE;
        }
        $binary = isset($o['include-binary']);
        $all    = $schema->tables($binary);

        if (isset($o['list-tables']) || $pairs === null) {
            $this->listTables($all, isset($o['json']));
            return self::EXIT_OK;
        }

        $errors = [];
        $plan   = self::plan(
            \array_map(static function (array $t): string {
                return (string) $t['name'];
            }, $all),
            (string) ($o['tables'] ?? ''),
            (string) ($o['exclude-tables'] ?? ''),
            $errors
        );
        if ($errors !== []) {
            foreach ($errors as $e) {
                $this->warn($e);
            }
            return self::EXIT_USAGE;
        }
        if ($plan === []) {
            $this->warn('No table to search.');
            return self::EXIT_USAGE;
        }

        $dryRun  = !isset($o['run']);
        $json    = isset($o['json']);
        $quiet   = isset($o['quiet']) || $json;
        $samples = isset($o['samples']) ? \max(0, (int) $o['samples']) : 5;
        $engine  = new SearchReplace($schema, $pairs, [
            'dryRun'   => $dryRun,
            'pageSize' => (int) ($o['page-size'] ?? SearchReplace::DEFAULT_PAGE_SIZE),
            'include'  => (string) ($o['include-columns'] ?? ''),
            'exclude'  => (string) ($o['exclude-columns'] ?? ''),
            'binary'   => $binary,
            'preview'  => 160,
        ]);

        if (!$quiet) {
            $this->say(SearchReplace::NAME . ' ' . SearchReplace::VERSION . ($dryRun ? ' — DRY RUN: nothing is written (add --run to write)' : ' — RUN: changes are written'));
            $this->say('Connected with ' . $db->driver() . (Database::encrypted($db) ? ' (encrypted)' : '') . ' to ' . $db->serverVersion() . ', database ' . $schema->name() . '.');
            $this->say(($pairs->isRegex() ? 'Regular expressions' : 'Searches') . ', in this order:');
            foreach ($pairs->pairs() as [$s, $r]) {
                $this->say('  ' . $s . '  →  ' . ($r === '' ? '(nothing)' : $r));
            }
            if (!$dryRun && !$pairs->idempotent()) {
                $this->say('Note: a replacement holds its search; running this twice would apply it twice.');
            }
            $this->say('');
        }

        $report   = new Report($samples);
        $progress = null;
        if (!$quiet && \function_exists('stream_isatty') && @\stream_isatty($this->err)) {
            $progress = function (string $table, array $stats): void {
                $this->progress($table, $stats);
            };
        }
        $t0 = \microtime(true);
        $engine->run($plan, null, 0.0, $report, $progress);
        $this->endProgress();
        $seconds = \microtime(true) - $t0;

        if ($json) {
            $this->say((string) \json_encode([
                'name'     => SearchReplace::NAME,
                'version'  => SearchReplace::VERSION,
                'dryRun'   => $dryRun,
                'database' => $schema->name(),
                'driver'   => $db->driver(),
                'pairs'    => $pairs->pairs(),
                'regex'    => $pairs->isRegex(),
                'tables'   => $plan,
                'seconds'  => \round($seconds, 3),
                'report'   => $report->toArray(),
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE));
        } else {
            $this->printReport($report, $plan, $dryRun, $seconds, $samples > 0);
        }

        if ($report->fatalError() !== null) {
            return self::EXIT_STOPPED;
        }
        return $report->totals()['failed'] > 0 ? self::EXIT_FAILED : self::EXIT_OK;
    }

    /**
     * The tables to run, in the database's order: all of them, or those
     * --tables names, less those --exclude-tables names. Both take names
     * separated by commas, « * » and « ? » as wildcards.
     *
     * @param string[] $all
     * @param string[] $errors filled with the names that match no table
     * @return string[]
     */
    public static function plan(array $all, string $only, string $exclude, array &$errors): array
    {
        $match = static function (string $list, string $what) use ($all, &$errors): array {
            $hit = [];
            foreach (\preg_split('/\s*,\s*/', \trim($list)) ?: [] as $pattern) {
                if ($pattern === '') {
                    continue;
                }
                $regex = '/^' . \strtr(\preg_quote($pattern, '/'), ['\*' => '.*', '\?' => '.']) . '$/';
                $found = false;
                foreach ($all as $t) {
                    if (\preg_match($regex, $t) === 1) {
                        $hit[$t] = true;
                        $found   = true;
                    }
                }
                if (!$found) {
                    $errors[] = 'No table matches « ' . $pattern . ' » (' . $what . ').';
                }
            }
            return $hit;
        };
        $keep = \trim($only) === '' ? \array_fill_keys($all, true) : $match($only, '--tables');
        $drop = \trim($exclude) === '' ? [] : $match($exclude, '--exclude-tables');
        $out  = [];
        foreach ($all as $t) {
            if (isset($keep[$t]) && !isset($drop[$t])) {
                $out[] = $t;
            }
        }
        return $out;
    }

    /** The help. */
    public static function usage(): string
    {
        return <<<'TXT'
DB Search & Replace — search and replace in a MySQL / MariaDB database,
serialized PHP and JSON values included. A DRY RUN unless --run is given.

Usage:
  php sr-cli.php --name=DB --user=USER --search=FROM --replace=TO [--search=… --replace=…] [options]
  php sr-cli.php --name=DB --user=USER --domain-from=old.com --domain-to=new.com [options]
  php sr-cli.php --name=DB --user=USER --list-tables

Connection
  -h, --host=HOST          default localhost; HOST:PORT and HOST:/path/to/socket work too
  -P, --port=PORT
      --socket=PATH
  -u, --user=USER
  -p, --pass=PASS          seen by other users of the server in the process list:
                           prefer the SRDB_PASS environment variable, or the prompt
  -n, --name=DB            the database
      --driver=DRIVER      auto (default: mysqli, else PDO), mysqli or pdo
      --tls                encrypt the connection (the server's certificate is not verified)
      --tls-ca=PATH        encrypt it and verify the server's certificate against this CA file

What to replace
  -s, --search=TEXT        a search; each is followed by its --replace, applied in order
  -r, --replace=TEXT       its replacement (--replace= deletes the search)
      --regex              the searches are PCRE patterns with delimiters: /old\.com/i
      --domain-from=HOST   Domain mode: an old domain…
      --domain-to=HOST     …and the new one, in the six forms of a URL, only where
                           the old host ends (old.com never touches old.com.au)
      --keep-http          Domain mode: keep http:// (by default it becomes https://)
      --www=MODE           Domain mode: keep (default), www (always www.) or apex (never www.)
      --subdomains         Domain mode: https://shop.old.com becomes https://shop.new.com too
      --keys               rewrite the keys of serialized arrays too (by default they are
                           kept, and a key holding a search is listed as left)

Where
  -t, --tables=LIST        only these tables (commas; * and ? are wildcards: wp_*)
      --exclude-tables=LIST
  -i, --include-columns=LIST   only these columns (« column » or « table.column »)
  -x, --exclude-columns=LIST   never these columns (wp_posts.guid, for one)
      --include-binary     search binary and blob columns too

Run
      --run                write the changes (without it: a dry run)
  -z, --dry-run            a dry run (the default)
      --page-size=N        rows read at a time (default 500)
      --samples=N          changes shown per table (default 5; 0 for none)
      --list-tables        list the tables and their text columns, then stop
      --json               print the report as JSON
      --quiet              print the report only
      --help, --version

Exit codes: 0 done, 1 bad arguments, 2 cannot connect, 3 rows refused by MySQL,
4 the run was stopped by an error. No backup is made: back the database up first.
TXT;
    }

    /**
     * @param array<int, array<string, mixed>> $tables
     */
    private function listTables(array $tables, bool $json): void
    {
        if ($json) {
            $out = [];
            foreach ($tables as $t) {
                unset($t['keyParams']);
                $out[] = $t;
            }
            $this->say((string) \json_encode($out, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE));
            return;
        }
        foreach ($tables as $t) {
            $cols = \array_map(static function (array $c): string {
                return $c['name'] . ($c['mode'] !== 'text' ? ' (' . $c['charset'] . ')' : '');
            }, $t['columns']);
            $key = '';
            if ($t['pk'] === []) {
                $key = '[no key: never changed] ';
            } elseif (($t['keyName'] ?? 'PRIMARY') !== 'PRIMARY') {
                $key = '[keyed by unique « ' . $t['keyName'] . ' »] ';
            }
            $this->say(\sprintf(
                '%-40s %12s rows  %s%s',
                $t['name'],
                \number_format((int) $t['rows']),
                $key,
                $cols === [] ? '(no text column)' : \implode(', ', $cols)
            ));
        }
    }

    /**
     * @param string[] $plan
     */
    private function printReport(Report $report, array $plan, bool $dryRun, float $seconds, bool $showSamples): void
    {
        $a     = $report->toArray();
        $width = 10;
        foreach ($plan as $t) {
            $width = \max($width, \strlen($t));
        }
        $width = \min($width, 48);
        $this->say(\sprintf('%-' . $width . 's %12s %10s %8s %8s', 'Table', 'Rows read', $dryRun ? 'To change' : 'Changed', 'Refused', 'Left'));
        foreach ($plan as $t) {
            $s = $report->tableStats($t);
            if ($s === null) {
                continue;
            }
            if ($s['skipped'] !== null) {
                $this->say(\sprintf('%-' . $width . 's skipped: %s', $t, Report::REASONS[$s['skipped']] ?? $s['skipped']));
                continue;
            }
            $this->say(\sprintf('%-' . $width . 's %12s %10s %8s %8s', $t, \number_format($s['read']), \number_format($s['changed']), \number_format($s['failed']), \number_format($s['unsafe'])));
        }
        $tot = $report->totals();
        $this->say(\sprintf('%-' . $width . 's %12s %10s %8s %8s', 'Total', \number_format($tot['read']), \number_format($tot['changed']), \number_format($tot['failed']), \number_format($tot['unsafe'])));
        $this->say('« Rows read » counts the rows holding a search (all rows with --regex).');

        if ($showSamples) {
            foreach ((array) $a['samples'] as $table => $list) {
                $this->say('');
                $this->say('Changes in ' . $table . ':');
                foreach ($list as $sm) {
                    $this->say('  ' . $sm['column'] . '  ' . $sm['key'] . '  [' . $sm['shape'] . ']');
                    $this->say('    - ' . self::oneLine($sm['before']));
                    $this->say('    + ' . self::oneLine($sm['after']));
                }
            }
        }
        if ($a['unsafe'] !== []) {
            $this->say('');
            $this->say('Left as they were (they hold a search but cannot be rewritten safely):');
            foreach ($a['unsafe'] as $u) {
                $this->say('  ' . $u['table'] . '.' . $u['column'] . '  ' . $u['key'] . '  — ' . (Report::SHAPES[$u['shape']] ?? $u['shape']));
            }
            if (\count($a['unsafe']) >= Report::LIST_CAP) {
                $this->say('  … the list stops at ' . Report::LIST_CAP . '; ' . \number_format($tot['unsafe']) . ' in all.');
            }
        }
        if ($a['failures'] !== []) {
            $this->say('');
            $this->say('Refused by MySQL (left as they were):');
            foreach ($a['failures'] as $f) {
                $this->say('  ' . $f['table'] . '  ' . $f['key'] . '  — error ' . $f['errno'] . ': ' . $f['message']);
            }
        }
        foreach ($a['warnings'] as $w) {
            $this->warn('Warning: ' . $w);
        }
        $this->say('');
        if ($a['fatal'] !== null) {
            $this->warn('STOPPED: ' . $a['fatal']);
            return;
        }
        $time = \sprintf('%.1f s', $seconds);
        if ($dryRun) {
            $this->say('Dry run done in ' . $time . ': ' . \number_format($tot['changed']) . ' row(s) would change. Nothing was written; add --run to write.');
        } else {
            $this->say('Done in ' . $time . ': ' . \number_format($tot['changed']) . ' row(s) changed' . ($tot['failed'] > 0 ? ', ' . \number_format($tot['failed']) . ' refused' : '') . '.');
        }
    }

    /** A snippet on one line: line breaks and tabs shown as ↵ and →. */
    private static function oneLine(string $s): string
    {
        return \strtr($s, ["\r\n" => '↵', "\n" => '↵', "\r" => '↵', "\t" => '→']);
    }

    /** The progress line of a table (on a terminal only). */
    private function progress(string $table, array $stats): void
    {
        if ($this->progressTable !== '' && $this->progressTable !== $table) {
            \fwrite($this->err, "\n");
        }
        $this->progressTable = $table;
        \fwrite($this->err, \sprintf("\r  %s: %s rows read, %s changed   ", $table, \number_format((int) $stats['read']), \number_format((int) $stats['changed'])));
    }

    /** End the progress line. */
    private function endProgress(): void
    {
        if ($this->progressTable !== '') {
            \fwrite($this->err, "\n\n");
            $this->progressTable = '';
        }
    }

    /** Ask the password on a terminal, without echo where stty is there. '' elsewhere. */
    private function askPassword(): string
    {
        if (!\function_exists('stream_isatty') || !@\stream_isatty($this->in)) {
            return '';
        }
        \fwrite($this->err, 'Password: ');
        $stty = null;
        if (\DIRECTORY_SEPARATOR === '/' && \function_exists('shell_exec')) {
            $stty = @\shell_exec('stty -g 2>/dev/null');
            if (\is_string($stty) && \trim($stty) !== '') {
                @\shell_exec('stty -echo 2>/dev/null');
            } else {
                $stty = null;
            }
        }
        $line = \fgets($this->in);
        if ($stty !== null) {
            @\shell_exec('stty ' . \escapeshellarg(\trim($stty)) . ' 2>/dev/null');
            \fwrite($this->err, "\n");
        }
        return \rtrim((string) $line, "\r\n");
    }

    private function say(string $line): void
    {
        \fwrite($this->out, $line . "\n");
    }

    private function warn(string $line): void
    {
        \fwrite($this->err, $line . "\n");
    }
}
