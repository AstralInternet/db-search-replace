<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * A connection through PHP's pdo_mysql extension.
 *
 * Exceptions on (ERRMODE_EXCEPTION), turned into DbException with MySQL's
 * error number. Values come back as strings (STRINGIFY_FETCHES: PHP 8.1
 * started to return ints natively). Prepares are emulated, as pdo_mysql
 * does by default: the values are escaped by the driver, in the connection's
 * character set, and a statement is kept for the length of the connection.
 *
 * The character set goes into the DSN. The TLS attributes are read by name,
 * from Pdo\Mysql::ATTR_* on PHP 8.4+ (8.5 deprecates PDO::MYSQL_ATTR_*).
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class PdoConnector implements Connector
{
    /** Prepared statements kept at most; the oldest is dropped past it. */
    private const MAX_STATEMENTS = 32;

    private \PDO $pdo;

    /** @var array<string, \PDOStatement> by SQL */
    private array $statements = [];

    private function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** True when this PHP has pdo_mysql. */
    public static function available(): bool
    {
        return \extension_loaded('pdo_mysql');
    }

    /**
     * Connect, in utf8mb4 (utf8 on a server too old for it; Database::
     * prepareSession() then sends SET NAMES and checks it).
     *
     * Each answer of the server is awaited $readTimeout seconds at most
     * (mysqlnd.net_read_timeout, read when the connection opens). With tls, the
     * connection is encrypted, and the server's certificate verified against
     * tlsCa when one is given. pdo_mysql never sends a local file unless asked.
     *
     * @param array{host: string, port: int, socket: string, user: string, pass: string, name: string, tls?: bool, tlsCa?: string} $c
     *        as Database::credentials() returns them (no « ; » in host, socket or name)
     * @throws DbException with MySQL's own message
     */
    public static function open(array $c, int $timeout, int $readTimeout = 3600): self
    {
        if (\function_exists('ini_set')) {
            @\ini_set('mysqlnd.net_read_timeout', (string) \max(1, $readTimeout));
        }
        $dsn = 'mysql:';
        if ($c['socket'] !== '') {
            $dsn .= 'unix_socket=' . $c['socket'];
        } else {
            $dsn .= 'host=' . $c['host'] . ($c['port'] > 0 ? ';port=' . $c['port'] : '');
        }
        if ($c['name'] !== '') {
            $dsn .= ';dbname=' . $c['name'];
        }
        $options = [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => true,
            \PDO::ATTR_STRINGIFY_FETCHES  => true,
            \PDO::ATTR_TIMEOUT            => \max(1, $timeout),
        ];
        if (!empty($c['tls'])) {
            // Any SSL attribute turns TLS on; without a CA, the certificate is not verified.
            $ca = (string) ($c['tlsCa'] ?? '');
            if ($ca !== '') {
                $options[self::mysqlAttr('SSL_CA')] = $ca;
            } else {
                $options[self::mysqlAttr('SSL_CIPHER')] = 'HIGH:!aNULL';
            }
            $options[self::mysqlAttr('SSL_VERIFY_SERVER_CERT')] = $ca !== '';
        }

        $last = null;
        foreach (['utf8mb4', 'utf8'] as $charset) {
            try {
                return new self(new \PDO($dsn . ';charset=' . $charset, $c['user'], $c['pass'], $options));
            } catch (\PDOException $e) {
                $last = self::wrap($e);
                // Only an unknown character set is worth a second try.
                if ($last->errno() !== 2019 && \stripos($e->getMessage(), 'character set') === false) {
                    break;
                }
            }
        }
        throw $last ?? new DbException('The connection failed.');
    }

    public function driver(): string
    {
        return 'pdo';
    }

    public function serverVersion(): string
    {
        try {
            return (string) $this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function select(string $sql, array $params = []): array
    {
        try {
            if ($params === []) {
                $stmt = @$this->pdo->query($sql);
            } else {
                $stmt = $this->statement($sql);
                @$stmt->execute(self::values($params));
            }
            if (!$stmt instanceof \PDOStatement) {
                return [];
            }
            $rows = $stmt->columnCount() > 0 ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
            $stmt->closeCursor();
            return \is_array($rows) ? $rows : [];
        } catch (\PDOException $e) {
            throw self::wrap($e);
        }
    }

    public function execute(string $sql, array $params = []): int
    {
        try {
            if ($params === []) {
                $n = @$this->pdo->exec($sql);
                return \is_int($n) ? \max(0, $n) : 0;
            }
            $stmt = $this->statement($sql);
            @$stmt->execute(self::values($params));
            return \max(0, $stmt->rowCount());
        } catch (\PDOException $e) {
            throw self::wrap($e);
        }
    }

    public function begin(): void
    {
        try {
            $this->pdo->beginTransaction();
        } catch (\PDOException $e) {
            throw self::wrap($e);
        }
    }

    public function commit(): void
    {
        try {
            $this->pdo->commit();
        } catch (\PDOException $e) {
            throw self::wrap($e);
        }
    }

    public function rollback(): void
    {
        try {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (\PDOException $e) {
            throw self::wrap($e);
        }
    }

    public function close(): void
    {
        $this->statements = [];
        // PDO closes when the last reference goes; this object is done.
    }

    /** The prepared statement of $sql, prepared once. */
    private function statement(string $sql): \PDOStatement
    {
        if (isset($this->statements[$sql])) {
            return $this->statements[$sql];
        }
        if (\count($this->statements) >= self::MAX_STATEMENTS) {
            unset($this->statements[\array_key_first($this->statements)]);
        }
        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            throw new DbException('The statement could not be prepared.');
        }
        return $this->statements[$sql] = $stmt;
    }

    /**
     * A pdo_mysql attribute by its name (« SSL_CA »): Pdo\Mysql::ATTR_SSL_CA
     * from PHP 8.4, PDO::MYSQL_ATTR_SSL_CA before (deprecated in 8.5).
     */
    private static function mysqlAttr(string $name): int
    {
        return \defined('Pdo\\Mysql::ATTR_' . $name)
            ? (int) \constant('Pdo\\Mysql::ATTR_' . $name)
            : (int) \constant('PDO::MYSQL_ATTR_' . $name);
    }

    /**
     * The parameters as execute() binds them: strings, and null for NULL.
     *
     * @param array<int, string|int|null> $params
     * @return array<int, ?string>
     */
    private static function values(array $params): array
    {
        $out = [];
        foreach (\array_values($params) as $p) {
            $out[] = $p === null ? null : (string) $p;
        }
        return $out;
    }

    /**
     * A PDOException as a DbException: the driver's error number (from
     * errorInfo, or from the « [1045] » of a connection error's message) and
     * the message without its SQLSTATE prefix.
     */
    private static function wrap(\PDOException $e): DbException
    {
        $errno = 0;
        if (\is_array($e->errorInfo) && isset($e->errorInfo[1]) && \is_numeric($e->errorInfo[1])) {
            $errno = (int) $e->errorInfo[1];
        }
        $message = $e->getMessage();
        if ($errno === 0 && \preg_match('/\[(\d{4})\]/', $message, $m) === 1) {
            $errno = (int) $m[1];
        }
        $message = (string) \preg_replace('/^SQLSTATE\[[0-9A-Z]+\]:?\s*(\[\d+\]\s*)?(General error:\s*\d+\s*)?/', '', $message);
        return new DbException(\trim($message) !== '' ? \trim($message) : 'Unknown MySQL error.', $errno);
    }
}
