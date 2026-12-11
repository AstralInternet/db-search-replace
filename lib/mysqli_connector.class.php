<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * A connection through PHP's mysqli extension.
 *
 * The same behaviour on PHP 7.4 to 8.5: mysqli's report mode is set to OFF,
 * so a failure answers false and is turned into a DbException here (PHP 8.1
 * made mysqli throw its own exceptions by default; 7.4 warned).
 *
 * select() escapes its parameters into the query (real_escape_string, in the
 * connection's character set): it needs neither mysqlnd nor get_result(),
 * which some old builds lack. execute() uses prepared statements, kept for
 * the length of the connection: a run sends the same UPDATE many times.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class MysqliConnector implements Connector
{
    /** Prepared statements kept at most; the oldest is closed past it. */
    private const MAX_STATEMENTS = 32;

    private \mysqli $conn;

    /** @var array<string, \mysqli_stmt> by SQL */
    private array $statements = [];

    /** True between begin() and commit() or rollback(). */
    private bool $inTransaction = false;

    private function __construct(\mysqli $conn)
    {
        $this->conn = $conn;
    }

    /** True when this PHP has mysqli. */
    public static function available(): bool
    {
        return \extension_loaded('mysqli');
    }

    /**
     * Connect, in utf8mb4 (utf8 on a server too old for it).
     *
     * Each answer of the server is awaited $readTimeout seconds at most
     * (mysqlnd waits a day by default). With tls, the connection is encrypted,
     * and the server's certificate verified against tlsCa when one is given.
     * LOAD DATA LOCAL INFILE is switched off once connected, whatever php.ini
     * says: a server could otherwise ask this PHP for any file it can read.
     *
     * @param array{host: string, port: int, socket: string, user: string, pass: string, name: string, tls?: bool, tlsCa?: string} $c
     *        as Database::credentials() returns them
     * @throws DbException with MySQL's own message (« Access denied… »)
     */
    public static function open(array $c, int $timeout, int $readTimeout = 3600): self
    {
        \mysqli_report(\MYSQLI_REPORT_OFF);
        $conn = \mysqli_init();
        if (!$conn instanceof \mysqli) {
            throw new DbException('mysqli could not start.');
        }
        $conn->options(\MYSQLI_OPT_CONNECT_TIMEOUT, \max(1, $timeout));
        if (\defined('MYSQLI_OPT_READ_TIMEOUT')) {
            $conn->options(\MYSQLI_OPT_READ_TIMEOUT, \max(1, $readTimeout));
        }
        $flags = 0;
        if (!empty($c['tls'])) {
            $ca = (string) ($c['tlsCa'] ?? '');
            if ($ca !== '') {
                $conn->ssl_set(null, null, $ca, null, null);
            }
            $flags = \MYSQLI_CLIENT_SSL | ($ca === '' ? \MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT : 0);
        }

        // PHP 7.4 wants an int port (null is refused under strict types).
        $default = \function_exists('ini_get') ? (int) \ini_get('mysqli.default_port') : 0;
        $port    = $c['port'] > 0 ? $c['port'] : ($default ?: 3306);
        $ok      = false;
        try {
            $ok = @$conn->real_connect(
                $c['host'],
                $c['user'],
                $c['pass'],
                $c['name'] === '' ? null : $c['name'],
                $port,
                $c['socket'] === '' ? null : $c['socket'],
                $flags
            );
        } catch (\Throwable $e) {
            throw new DbException($e->getMessage(), (int) $e->getCode());
        }
        if (!$ok) {
            $error = (string) \mysqli_connect_error();
            throw new DbException($error !== '' ? $error : 'The connection failed.', (int) \mysqli_connect_errno());
        }
        // After real_connect: set before, php.ini's mysqli.allow_local_infile wins.
        try {
            $conn->options(\MYSQLI_OPT_LOCAL_INFILE, 0);
            if (\defined('MYSQLI_OPT_LOAD_DATA_LOCAL_DIR')) {
                $conn->options(\constant('MYSQLI_OPT_LOAD_DATA_LOCAL_DIR'), null);
            }
        } catch (\Throwable $e) {
            @$conn->close();
            throw new DbException('LOAD DATA LOCAL INFILE could not be switched off: ' . $e->getMessage());
        }
        if (!@$conn->set_charset('utf8mb4') && !@$conn->set_charset('utf8')) {
            $error = (string) $conn->error;
            @$conn->close();
            throw new DbException('The connection could not be set to utf8mb4' . ($error !== '' ? ': ' . $error : '.'));
        }
        return new self($conn);
    }

    public function driver(): string
    {
        return 'mysqli';
    }

    public function serverVersion(): string
    {
        return (string) $this->conn->server_info;
    }

    public function select(string $sql, array $params = []): array
    {
        $query = $this->bind($sql, $params);
        try {
            $res = @$this->conn->query($query);
        } catch (\Throwable $e) {
            throw $this->error($e);
        }
        if ($res === false) {
            throw $this->error();
        }
        if (!$res instanceof \mysqli_result) {
            return [];
        }
        $rows = [];
        while (\is_array($row = $res->fetch_assoc())) {
            $rows[] = $row;
        }
        $res->free();
        return $rows;
    }

    public function execute(string $sql, array $params = []): int
    {
        try {
            if ($params === []) {
                if (@$this->conn->query($sql) === false) {
                    throw $this->error();
                }
                return \max(0, (int) $this->conn->affected_rows);
            }
            $stmt = $this->statement($sql);
            $args = [];
            foreach ($params as $p) {
                $args[] = $p === null ? null : (string) $p;
            }
            $stmt->bind_param(\str_repeat('s', \count($args)), ...$args);
            if (!@$stmt->execute()) {
                throw new DbException(
                    $stmt->error !== '' ? $stmt->error : (string) $this->conn->error,
                    $stmt->errno !== 0 ? $stmt->errno : (int) $this->conn->errno
                );
            }
            return \max(0, (int) $stmt->affected_rows);
        } catch (DbException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->error($e);
        }
    }

    public function begin(): void
    {
        if (!@$this->conn->begin_transaction()) {
            throw $this->error();
        }
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        if (!@$this->conn->commit()) {
            throw $this->error();
        }
        $this->inTransaction = false;
    }

    public function rollback(): void
    {
        $this->inTransaction = false;
        if (!@$this->conn->rollback()) {
            throw $this->error();
        }
    }

    public function close(): void
    {
        if ($this->inTransaction) {
            // A page left half done is never committed by a close.
            @$this->conn->rollback();
            $this->inTransaction = false;
        }
        foreach ($this->statements as $stmt) {
            @$stmt->close();
        }
        $this->statements = [];
        @$this->conn->close();
    }

    /** The prepared statement of $sql, prepared once. */
    private function statement(string $sql): \mysqli_stmt
    {
        if (isset($this->statements[$sql])) {
            return $this->statements[$sql];
        }
        if (\count($this->statements) >= self::MAX_STATEMENTS) {
            $oldest = \array_key_first($this->statements);
            @$this->statements[$oldest]->close();
            unset($this->statements[$oldest]);
        }
        $stmt = @$this->conn->prepare($sql);
        if (!$stmt instanceof \mysqli_stmt) {
            throw $this->error();
        }
        return $this->statements[$sql] = $stmt;
    }

    /**
     * $sql with each « ? » outside a quoted string replaced by its parameter,
     * escaped: null as NULL, an int as itself, anything else as a string.
     *
     * @param array<int, string|int|null> $params
     */
    private function bind(string $sql, array $params): string
    {
        if ($params === []) {
            return $sql;
        }
        $params = \array_values($params);
        $out    = '';
        $next   = 0;
        $quote  = '';
        $n      = \strlen($sql);
        for ($i = 0; $i < $n; $i++) {
            $ch = $sql[$i];
            if ($quote !== '') {
                $out .= $ch;
                if ($ch === '\\' && $quote !== '`' && $i + 1 < $n) {
                    $out .= $sql[++$i];
                } elseif ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $out  .= $ch;
                continue;
            }
            if ($ch !== '?') {
                $out .= $ch;
                continue;
            }
            if (!\array_key_exists($next, $params)) {
                throw new \LogicException('More placeholders than parameters in: ' . $sql);
            }
            $p = $params[$next++];
            if ($p === null) {
                $out .= 'NULL';
            } elseif (\is_int($p)) {
                $out .= (string) $p;
            } else {
                $out .= "'" . $this->conn->real_escape_string((string) $p) . "'";
            }
        }
        if ($next !== \count($params)) {
            throw new \LogicException('More parameters than placeholders in: ' . $sql);
        }
        return $out;
    }

    /** The connection's last error as a DbException (or $e's, when mysqli threw). */
    private function error(?\Throwable $e = null): DbException
    {
        $errno = (int) $this->conn->errno;
        $error = (string) $this->conn->error;
        if ($e !== null && $error === '') {
            $error = $e->getMessage();
            $errno = (int) $e->getCode();
        }
        return new DbException($error !== '' ? $error : 'Unknown MySQL error.', $errno);
    }
}
