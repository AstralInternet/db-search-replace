<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * The web side: the page's headers and settings (index.php writes the page
 * itself), and the AJAX answers. Every AJAX call is a POST of a JSON body
 * with the header « X-SRDB: 1 » — a header another site's page cannot send
 * without the browser asking this server first, which it never allows.
 *
 * Actions:
 *   connect  the database's tables (or, without a database name, the
 *            databases this user can see)
 *   prepare  the pairs of a form, checked (and the Domain mode's six pairs)
 *   step     a few seconds of a run, from a cursor; the next cursor and what
 *            was found (see SearchReplace)
 *   delete   remove the tool's own files from the server
 *
 * Nothing is stored on the server: the credentials come with every call and
 * live for that call only, and the run's place (the cursor) is the page's
 * to keep.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class WebApp
{
    /** Seconds of work per AJAX step, at most. */
    public const STEP_SECONDS = 5.0;

    /** Samples kept per table in one step's answer. */
    private const STEP_SAMPLES = 10;

    /** Files of the folder layout the delete action may remove, beside the entry point, when they are ours. */
    private const ROOT_FILES = ['sr-cli.php', 'README.md', 'LICENSE', 'CHANGELOG.md'];

    private string $entry;
    private bool $bundle;

    /**
     * @param string $entry  the path of the entry point (index.php, or the single file)
     * @param bool   $bundle true in the single-file build
     */
    public function __construct(string $entry, bool $bundle)
    {
        $this->entry  = $entry;
        $this->bundle = $bundle;
    }

    /** True when this request is an AJAX call (a POST). */
    public static function isAjax(): bool
    {
        return \strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    }

    /** Answer an AJAX call, in JSON. */
    public function handleAjax(): void
    {
        @\ini_set('display_errors', '0');
        \ob_start();
        $status = 200;
        try {
            if (($_SERVER['HTTP_X_SRDB'] ?? '') !== '1') {
                $status = 403;
                throw new \InvalidArgumentException('Refused: this request did not come from the tool\'s own page.');
            }
            $in = \json_decode((string) \file_get_contents('php://input'), true);
            if (!\is_array($in)) {
                throw new \InvalidArgumentException('The request could not be read.');
            }
            switch ((string) ($in['action'] ?? '')) {
                case 'connect':
                    $out = $this->connect($in);
                    break;
                case 'prepare':
                    $out = $this->prepare($in);
                    break;
                case 'step':
                    $out = $this->step($in);
                    break;
                case 'delete':
                    $out = $this->delete();
                    break;
                default:
                    throw new \InvalidArgumentException('Unknown action.');
            }
            $out = ['ok' => true] + $out;
        } catch (DbException $e) {
            $out = ['ok' => false, 'error' => $e->getMessage(), 'errno' => $e->errno()];
        } catch (\InvalidArgumentException $e) {
            $out = ['ok' => false, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $out = ['ok' => false, 'error' => 'Unexpected error: ' . $e->getMessage()];
        }
        \ob_end_clean();

        if (!\headers_sent()) {
            \http_response_code($status);
            self::commonHeaders();
            \header('Content-Type: application/json; charset=utf-8');
        }
        echo \json_encode(
            $out,
            \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR
        );
    }

    /**
     * Send the page's headers; returns the nonce its inline script and style
     * carry (the Content-Security-Policy allows nothing else).
     */
    public function pageHeaders(): string
    {
        $nonce = \base64_encode(\random_bytes(18));
        if (!\headers_sent()) {
            self::commonHeaders();
            \header('Content-Type: text/html; charset=utf-8');
            \header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; "
                . "connect-src 'self'; img-src 'self' data:; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");
        }
        return $nonce;
    }

    /**
     * What the page's script needs at load.
     *
     * @return array<string, mixed>
     */
    public function environment(): array
    {
        return [
            'name'        => SearchReplace::NAME,
            'version'     => SearchReplace::VERSION,
            'php'         => \PHP_VERSION,
            'drivers'     => Database::availableDrivers(),
            'https'       => self::isHttps(),
            'bundle'      => $this->bundle,
            'stepSeconds' => $this->budget(),
            'pageSize'    => SearchReplace::DEFAULT_PAGE_SIZE,
            'reasons'     => Report::REASONS,
            'shapes'      => Report::SHAPES,
        ];
    }

    /** The seconds of one step: STEP_SECONDS, less on a server with a short max_execution_time. */
    private function budget(): float
    {
        $max = (int) \ini_get('max_execution_time');
        return $max > 0 ? \min(self::STEP_SECONDS, \max(1.0, $max / 4)) : self::STEP_SECONDS;
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private function connect(array $in): array
    {
        $db = $this->open($in);
        try {
            $schema = new Database($db);
            $out    = ['driver' => $db->driver(), 'server' => $db->serverVersion(), 'database' => $schema->name()];
            if ($schema->name() === '') {
                return $out + ['databases' => $schema->databases()];
            }
            $tables = [];
            foreach ($schema->tables(true) as $t) {
                unset($t['keyParams']);
                $tables[] = $t;
            }
            return $out + ['tables' => $tables];
        } finally {
            $db->close();
        }
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private function prepare(array $in): array
    {
        $pairs = Pairs::fromInput((array) ($in['job'] ?? []));
        return ['pairs' => $pairs->pairs(), 'idempotent' => $pairs->idempotent(), 'regex' => $pairs->isRegex()];
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private function step(array $in): array
    {
        // The slice's length comes from the server's own limit, read before
        // this request raises it for itself.
        $budget = $this->budget();
        @\set_time_limit(120);
        \ignore_user_abort(true);

        $job    = (array) ($in['job'] ?? []);
        $pairs  = Pairs::fromInput($job);
        $tables = [];
        foreach ((array) ($job['tables'] ?? []) as $t) {
            if (\is_string($t) && $t !== '') {
                $tables[] = $t;
            }
        }
        if ($tables === []) {
            throw new \InvalidArgumentException('Pick at least one table.');
        }
        $cursor = isset($in['cursor']) && \is_array($in['cursor']) ? $in['cursor'] : null;

        $db = $this->open($in);
        try {
            $schema = new Database($db);
            if ($schema->name() === '') {
                throw new \InvalidArgumentException('Choose a database first.');
            }
            $engine = new SearchReplace($schema, $pairs, [
                'dryRun'   => !\array_key_exists('dryRun', $job) || (bool) $job['dryRun'],
                'pageSize' => (int) ($job['pageSize'] ?? SearchReplace::DEFAULT_PAGE_SIZE),
                'include'  => $job['include'] ?? [],
                'exclude'  => $job['exclude'] ?? [],
                'binary'   => !empty($job['binary']),
            ]);
            $report = new Report(self::STEP_SAMPLES);
            $t0     = \microtime(true);
            $next   = $engine->run($tables, $cursor, $budget, $report);
            return [
                'cursor'  => $next,
                'done'    => $next === null,
                'report'  => $report->toArray(),
                'seconds' => \round(\microtime(true) - $t0, 3),
            ];
        } finally {
            $db->close();
        }
    }

    /**
     * Remove the tool from the server: the single file, or the entry point,
     * lib/ and the files beside it that are the tool's (checked by their
     * content, so a README.md of someone else's stays).
     *
     * @return array{deleted: string[], left: string[]}
     */
    private function delete(): array
    {
        $dir   = \dirname($this->entry);
        $files = [$this->entry];
        $lib   = $dir . '/lib';
        if (!$this->bundle) {
            foreach (self::ROOT_FILES as $f) {
                if (\is_file($dir . '/' . $f) && self::ours($dir . '/' . $f)) {
                    $files[] = $dir . '/' . $f;
                }
            }
            if (\is_file($lib . '/autoload.php') && self::ours($lib . '/autoload.php') && \defined(__NAMESPACE__ . '\LIB_FILES')) {
                foreach (\array_merge(\constant(__NAMESPACE__ . '\LIB_FILES'), ['autoload.php', '.htaccess']) as $f) {
                    if (\is_file($lib . '/' . $f)) {
                        $files[] = $lib . '/' . $f;
                    }
                }
            }
        }

        $deleted = [];
        $left    = [];
        foreach ($files as $f) {
            $shown = \ltrim(\substr($f, \strlen($dir)), '/\\');
            if (@\unlink($f)) {
                $deleted[] = $shown;
            } else {
                $left[] = $shown;
            }
        }
        if (!$this->bundle && \is_dir($lib)) {
            @\rmdir($lib);
        }
        return ['deleted' => $deleted, 'left' => $left];
    }

    /** True when the start of $path names this tool. */
    private static function ours(string $path): bool
    {
        $head = (string) @\file_get_contents($path, false, null, 0, 4096);
        return \strpos($head, 'DB Search & Replace') !== false || \strpos($head, 'Astral360') !== false;
    }

    /**
     * A connection with the credentials of the call.
     *
     * @param array<string, mixed> $in
     */
    private function open(array $in): Connector
    {
        $creds = (array) ($in['db'] ?? []);
        return Database::connect($creds, (string) ($creds['driver'] ?? 'auto'), 10);
    }

    /** The headers of every answer. */
    private static function commonHeaders(): void
    {
        \header('Cache-Control: no-store, max-age=0');
        \header('X-Content-Type-Options: nosniff');
        \header('X-Frame-Options: DENY');
        \header('Referrer-Policy: no-referrer');
        \header('X-Robots-Tag: noindex, nofollow');
    }

    /** True when the page is served over HTTPS (or behind a proxy that says so). */
    private static function isHttps(): bool
    {
        $https = \strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        return ($https !== '' && $https !== 'off')
            || \strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    }
}
