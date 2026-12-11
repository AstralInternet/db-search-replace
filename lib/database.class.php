<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * Opening a connection (connect(): mysqli first, pdo_mysql when mysqli is
 * missing, or the driver asked for), and what the database holds, read from
 * information_schema: its tables, their primary key, and the columns a run
 * may rewrite.
 *
 * A row is named by the table's key: its primary key, or else a unique key
 * whose columns are all NOT NULL (Ninja Forms' tables, for one, have only
 * that). A table with neither cannot be changed row by row: it is skipped.
 *
 * A column a run may rewrite is a char, varchar, *text or json column — and,
 * when asked, a binary, varbinary or *blob column — that is neither
 * generated (MySQL refuses the UPDATE) nor part of the key (a run pages
 * through a table by its key). Each says how it is read (its mode):
 *   text   UTF-8 (utf8mb4, utf8, utf8mb3, ascii) or json: read and written as
 *          text over the utf8mb4 connection;
 *   bytes  another character set (latin1, cp1251…) or a binary column: read
 *          and written as its own bytes, so a serialized length stays true in
 *          the column's own encoding;
 *   none   UTF-16 and UTF-32: a search typed in UTF-8 can never match them.
 *
 * Each session gets STRICT_ALL_TABLES added to its sql_mode: a rewritten
 * value too long for its column is then refused (and reported), never cut
 * short in silence — a serialized value cut short can no longer be read.
 *
 * Any table or column name is accepted (1 to 64 bytes, no NUL) and quoted
 * with backticks, a backtick doubled.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class Database
{
    /** The data types read as text. */
    private const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json'];

    /** The data types read as bytes, when binary columns are included. */
    private const BINARY_TYPES = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

    /** Character sets read as text over the utf8mb4 connection. */
    private const TEXT_CHARSETS = ['', 'utf8mb4', 'utf8', 'utf8mb3', 'ascii'];

    /** Character sets a search typed in UTF-8 cannot match. */
    private const NONE_CHARSETS = ['ucs2', 'utf16', 'utf16le', 'utf32'];

    /** Integer types: a key value is compared as an exact number, never as a float. */
    private const INTEGER_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'];

    /** Character sets of one byte per character: a length in characters is a length in bytes. */
    private const SINGLE_BYTE_CHARSETS = [
        'binary', 'ascii', 'latin1', 'latin2', 'latin5', 'latin7', 'cp1250', 'cp1251', 'cp1256', 'cp1257',
        'cp850', 'cp852', 'cp866', 'dec8', 'greek', 'hebrew', 'hp8', 'keybcs2', 'koi8r', 'koi8u',
        'macce', 'macroman', 'swe7', 'tis620', 'armscii8', 'geostd8',
    ];

    /** Databases every server has, never offered. */
    private const SYSTEM_DATABASES = ['information_schema', 'performance_schema', 'mysql', 'sys'];

    private Connector $db;
    private string $name;

    /** @param Connector $db an open connection; its current database is read from it */
    public function __construct(Connector $db)
    {
        $this->db   = $db;
        $rows       = $db->select('SELECT DATABASE() AS db');
        $this->name = (string) ($rows[0]['db'] ?? '');
    }

    /**
     * Open a connection with $creds (see credentials()) through $driver:
     * 'auto' (mysqli, else pdo_mysql), 'mysqli' or 'pdo', and prepare its
     * session (prepareSession()).
     *
     * @param array<string, mixed> $creds
     * @param int $timeout     seconds to connect
     * @param int $readTimeout seconds one answer of the server may take (a server that
     *        never answers would otherwise hold this PHP process for a day)
     * @throws DbException|\InvalidArgumentException
     */
    public static function connect(array $creds, string $driver = 'auto', int $timeout = 10, int $readTimeout = 3600): Connector
    {
        $c      = self::credentials($creds);
        $driver = \strtolower(\trim($driver));
        if ($driver === '' || $driver === 'auto') {
            $order = ['mysqli', 'pdo'];
        } elseif ($driver === 'mysqli' || $driver === 'pdo') {
            $order = [$driver];
        } else {
            throw new \InvalidArgumentException('Unknown driver « ' . $driver . ' »: use auto, mysqli or pdo.');
        }

        $conn = null;
        try {
            foreach ($order as $d) {
                if ($d === 'mysqli' && MysqliConnector::available()) {
                    $conn = MysqliConnector::open($c, $timeout, $readTimeout);
                    break;
                }
                if ($d === 'pdo' && PdoConnector::available()) {
                    $conn = PdoConnector::open($c, $timeout, $readTimeout);
                    break;
                }
            }
        } catch (DbException $e) {
            throw self::explain($e, $c);
        }
        if ($conn === null) {
            throw new DbException(\count($order) === 1
                ? 'This PHP does not have the ' . ($order[0] === 'pdo' ? 'pdo_mysql' : 'mysqli') . ' extension.'
                : 'This PHP has neither mysqli nor pdo_mysql: it cannot reach MySQL.');
        }
        try {
            self::prepareSession($conn);
        } catch (DbException $e) {
            $conn->close();
            throw $e;
        }
        return $conn;
    }

    /**
     * Make a new connection's session fit for a run:
     *   - utf8mb4 on both sides, checked: a session in utf8 (3 bytes) or
     *     latin1 would read every emoji as « ? » and write it back so. PDO
     *     only names the character set in its handshake, which a server may
     *     override (init_connect, skip-character-set-client-handshake): SET
     *     NAMES is sent for it. utf8 is accepted only from a server that does
     *     not know utf8mb4 (its columns cannot hold more);
     *   - STRICT_ALL_TABLES added to sql_mode, and longer network timeouts:
     *     best effort, as a managed server may refuse them.
     *
     * @throws DbException the character set cannot be set
     */
    public static function prepareSession(Connector $conn): void
    {
        if ($conn->driver() !== 'mysqli') {
            try {
                $conn->execute('SET NAMES utf8mb4');
            } catch (DbException $e) {
                if ($e->errno() !== 1115) {
                    throw $e;
                }
                $conn->execute('SET NAMES utf8');
            }
        }
        $row = $conn->select('SELECT @@character_set_client AS client, @@character_set_connection AS conn, @@character_set_results AS results')[0] ?? [];
        $set = \array_values(\array_unique(\array_map(static function ($v): string {
            return \strtolower((string) $v);
        }, $row)));
        if ($set !== ['utf8mb4']) {
            $utf8 = $set !== [] && \array_diff($set, ['utf8', 'utf8mb3']) === [];
            if (!$utf8 || $conn->select("SHOW CHARACTER SET LIKE 'utf8mb4'") !== []) {
                throw new DbException('The connection could not be set to utf8mb4 (the server keeps ' . (\implode(', ', $set) ?: 'another character set')
                    . '): rows rewritten through it would lose their characters (an emoji becomes « ? »). Nothing was read or written.');
            }
        }

        // Best effort: a managed server may refuse these, and its defaults then stand.
        foreach ([
            'SET SESSION net_read_timeout = 600, net_write_timeout = 600',
            "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES')",
        ] as $sql) {
            try {
                $conn->execute($sql);
            } catch (DbException $e) {
                // Kept going: see above.
            }
        }
    }

    /** True when the session's connection is encrypted (TLS). */
    public static function encrypted(Connector $conn): bool
    {
        try {
            foreach ($conn->select("SHOW SESSION STATUS LIKE 'Ssl_cipher'") as $row) {
                if ((string) ($row['Value'] ?? $row['VALUE'] ?? \end($row)) !== '') {
                    return true;
                }
            }
        } catch (DbException $e) {
            // Unknown: said as not encrypted.
        }
        return false;
    }

    /**
     * A connection error made plain about what to do: a server that requires
     * TLS (3159, Azure, PlanetScale) asks for the TLS option.
     *
     * @param array<string, mixed> $c
     */
    private static function explain(DbException $e, array $c): DbException
    {
        if (empty($c['tls']) && ($e->errno() === 3159 || \stripos($e->getMessage(), 'insecure transport') !== false)) {
            return new DbException($e->getMessage() . ' This server requires an encrypted connection: tick « Encrypt the connection (TLS) » (command line: --tls).', $e->errno());
        }
        return $e;
    }

    /** @return string[] the drivers this PHP has, in the order connect() tries them */
    public static function availableDrivers(): array
    {
        $out = [];
        if (MysqliConnector::available()) {
            $out[] = 'mysqli';
        }
        if (PdoConnector::available()) {
            $out[] = 'pdo';
        }
        return $out;
    }

    /**
     * The credentials as typed, made ready: host (default localhost; « host:port »
     * and « host:/path/to/socket » are split), port, socket, user, pass, name,
     * tls (bool: encrypt the connection) and tlsCa (the path of the CA
     * certificate that verifies the server; '' to encrypt without verifying).
     * A persistent connection (« p:host ») is refused: one left open would keep
     * its transaction and its locks.
     *
     * @param array<string, mixed> $in
     * @return array{host: string, port: int, socket: string, user: string, pass: string, name: string, tls: bool, tlsCa: string}
     * @throws \InvalidArgumentException
     */
    public static function credentials(array $in): array
    {
        foreach (['host', 'port', 'socket', 'name', 'user', 'pass', 'tlsCa'] as $k) {
            if (isset($in[$k]) && !\is_scalar($in[$k])) {
                throw new \InvalidArgumentException('The ' . $k . ' must be text.');
            }
        }
        $host   = \trim((string) ($in['host'] ?? ''));
        $port   = (int) ($in['port'] ?? 0);
        $socket = \trim((string) ($in['socket'] ?? ''));
        $name   = \trim((string) ($in['name'] ?? ''));
        $user   = (string) ($in['user'] ?? '');
        $pass   = (string) ($in['pass'] ?? '');
        $tls    = !empty($in['tls']);
        $tlsCa  = \trim((string) ($in['tlsCa'] ?? ''));

        if (\preg_match('/^p:/i', $host) === 1) {
            throw new \InvalidArgumentException('« ' . $host . ' » asks for a persistent connection (« p: »): this tool does not use one, as a run it leaves open would keep its locks. Remove « p: » from the host.');
        }
        foreach (['host' => [$host, 255], 'socket' => [$socket, 255], 'user' => [$user, 128], 'password' => [$pass, 1024], 'CA certificate path' => [$tlsCa, 1024]] as $what => [$value, $max]) {
            if (\strlen($value) > $max) {
                throw new \InvalidArgumentException('The ' . $what . ' is longer than ' . $max . ' bytes.');
            }
        }
        if ($tlsCa !== '') {
            $tls = true;
        }

        if (\preg_match('/^\[([0-9a-fA-F:.]+)\](?::(\d{1,5}))?$/', $host, $m) === 1) {
            $host = $m[1];
            if ($port === 0 && isset($m[2])) {
                $port = (int) $m[2];
            }
        } elseif ($socket === '' && \preg_match('#^([^:]*):(/.+)$#', $host, $m) === 1) {
            $host   = $m[1];
            $socket = $m[2];
        } elseif (\preg_match('/^([^:]+):(\d{1,5})$/', $host, $m) === 1) {
            $host = $m[1];
            if ($port === 0) {
                $port = (int) $m[2];
            }
        }
        if ($host === '') {
            $host = 'localhost';
        }
        if ($port < 0 || $port > 65535) {
            throw new \InvalidArgumentException('The port must be a number from 1 to 65535.');
        }
        foreach (['host' => $host, 'socket' => $socket, 'database name' => $name] as $what => $value) {
            if (\strpbrk($value, ";\0\r\n") !== false) {
                throw new \InvalidArgumentException('The ' . $what . ' cannot hold « ; » or a line break.');
            }
        }
        if (\strlen($name) > 64) {
            throw new \InvalidArgumentException('A database name has 64 characters at most.');
        }
        if (\strpbrk($user, "\0\r\n") !== false || \strpos($pass, "\0") !== false) {
            throw new \InvalidArgumentException('The user and the password cannot hold a line break.');
        }
        if (\strpbrk($tlsCa, "\0\r\n") !== false) {
            throw new \InvalidArgumentException('The CA certificate path cannot hold a line break.');
        }
        return [
            'host'   => $host,
            'port'   => $port,
            'socket' => $socket,
            'user'   => $user,
            'pass'   => $pass,
            'name'   => $name,
            'tls'    => $tls,
            'tlsCa'  => $tlsCa,
        ];
    }

    /**
     * True when $c reaches a server on this machine: localhost, a 127.*
     * address, ::1, or a local socket or Windows pipe.
     *
     * @param array<string, mixed> $c as credentials() returns them
     */
    public static function isLocal(array $c): bool
    {
        $host = \strtolower((string) $c['host']);
        if (!\in_array($host, ['localhost', '::1', '.'], true) && \preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host) !== 1) {
            return false;
        }
        $socket = (string) $c['socket'];
        if ($socket === '') {
            return $host !== '.';
        }
        // A socket file, or a pipe's name: never a path to any other file.
        return $host === '.'
            ? \preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $socket) === 1
            : \preg_match('#^/[A-Za-z0-9_./-]+\.sock$#', $socket) === 1 && \strpos($socket, '..') === false;
    }

    /** The current database's name ('' when none was chosen). */
    public function name(): string
    {
        return $this->name;
    }

    /** The connection. */
    public function connection(): Connector
    {
        return $this->db;
    }

    /**
     * The databases this user can see, system ones left out.
     *
     * @return string[]
     */
    public function databases(): array
    {
        $out = [];
        foreach ($this->db->select('SHOW DATABASES') as $row) {
            $name = (string) \reset($row);
            if ($name !== '' && !\in_array(\strtolower($name), self::SYSTEM_DATABASES, true)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * Every base table (views left out), by name, with its key and the
     * columns a run may rewrite: three queries whatever the number of tables.
     *
     * @return array<int, array<string, mixed>> see describe()
     */
    public function tables(bool $binary = false): array
    {
        return $this->describe(null, $binary);
    }

    /**
     * One table as tables() describes it; null when it is not a base table
     * of this database.
     *
     * @return ?array<string, mixed>
     */
    public function table(string $name, bool $binary = false): ?array
    {
        if (!self::validIdentifier($name)) {
            return null;
        }
        $all = $this->describe($name, $binary);
        return $all[0] ?? null;
    }

    /**
     * The length of $value as $column counts it against its limit, or null
     * when it cannot be told here (characters of a multi-byte charset other
     * than UTF-8, read as bytes): MySQL then decides.
     *
     * @param array<string, mixed> $column a column as describe() gives it
     */
    public static function length(string $value, array $column): ?int
    {
        if (($column['limitUnit'] ?? 'bytes') === 'bytes') {
            return \strlen($value);
        }
        if ($column['mode'] === 'text') {
            // UTF-8: every byte but the continuation bytes starts a character.
            return \strlen($value) - (int) \preg_match_all('/[\x80-\xBF]/', $value);
        }
        return \in_array($column['charset'], self::SINGLE_BYTE_CHARSETS, true) ? \strlen($value) : null;
    }

    /**
     * Bytes of MySQL's latin1 (which is cp1252, its five unassigned bytes
     * kept as the C1 controls) as UTF-8. No mbstring needed.
     */
    public static function cp1252ToUtf8(string $bytes): string
    {
        return \strtr($bytes, self::cp1252Map());
    }

    /** UTF-8 text as MySQL latin1 bytes; null when a character has no latin1 byte or the text is not UTF-8. */
    public static function utf8ToCp1252(string $text): ?string
    {
        if (\preg_match('//u', $text) !== 1) {
            return null;
        }
        $bytes = \strtr($text, \array_flip(self::cp1252Map()));
        return self::cp1252ToUtf8($bytes) === $text ? $bytes : null;
    }

    /** @return array<string, string> each byte 0x80-0xFF => its character in UTF-8 */
    private static function cp1252Map(): array
    {
        static $map = null;
        if ($map === null) {
            $map  = [];
            $high = [
                0x20AC, 0x0081, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x02C6, 0x2030, 0x0160, 0x2039, 0x0152, 0x008D, 0x017D, 0x008F,
                0x0090, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161, 0x203A, 0x0153, 0x009D, 0x017E, 0x0178,
            ];
            for ($b = 0x80; $b <= 0xFF; $b++) {
                $cp      = $b < 0xA0 ? $high[$b - 0x80] : $b;
                $map[\chr($b)] = $cp < 0x800
                    ? \chr(0xC0 | ($cp >> 6)) . \chr(0x80 | ($cp & 0x3F))
                    : \chr(0xE0 | ($cp >> 12)) . \chr(0x80 | (($cp >> 6) & 0x3F)) . \chr(0x80 | ($cp & 0x3F));
            }
        }
        return $map;
    }

    /** True for a name MySQL could hold: 1 to 64 bytes, no NUL. */
    public static function validIdentifier(string $name): bool
    {
        return $name !== '' && \strlen($name) <= 64 && \strpos($name, "\0") === false;
    }

    /** An identifier between backticks, a backtick doubled. */
    public static function quote(string $name): string
    {
        return '`' . \str_replace('`', '``', $name) . '`';
    }

    /** How a column of $charset is read: 'text', 'bytes' or 'none' (see the header). */
    public static function mode(string $charset): string
    {
        $charset = \strtolower($charset);
        if (\in_array($charset, self::TEXT_CHARSETS, true)) {
            return 'text';
        }
        return \in_array($charset, self::NONE_CHARSETS, true) ? 'none' : 'bytes';
    }

    /**
     * The tables (all, or $only), each:
     *   name, rows (the server's estimate), size (bytes), engine,
     *   pk        the key's columns, in key order ([] when none),
     *   keyName   'PRIMARY', the name of the unique key used, or '' when none,
     *   keyParams the placeholder of each key column in a WHERE: « ? », or
     *             a CAST to an exact number for a numeric key, so a big
     *             integer is never compared as a float,
     *   columns   the columns a run may rewrite: name, type, charset, mode,
     *             limit (the longest value it takes, 0 for none) and
     *             limitUnit ('chars' or 'bytes').
     *
     * @return array<int, array<string, mixed>>
     */
    private function describe(?string $only, bool $binary): array
    {
        $where  = 'TABLE_SCHEMA = ?' . ($only !== null ? ' AND TABLE_NAME = ?' : '');
        $sWhere = 's.TABLE_SCHEMA = ?' . ($only !== null ? ' AND s.TABLE_NAME = ?' : '');
        $params = $only !== null ? [$this->name, $only] : [$this->name];

        $tables = $this->db->select(
            "SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH AS SIZE_BYTES, ENGINE
               FROM information_schema.TABLES
              WHERE $where AND TABLE_TYPE = 'BASE TABLE'
              ORDER BY TABLE_NAME",
            $params
        );
        if ($tables === []) {
            return [];
        }

        // Every unique key with its columns, the primary key first.
        $indexes = [];
        foreach ($this->db->select(
            "SELECT s.TABLE_NAME, s.INDEX_NAME, s.COLUMN_NAME, c.DATA_TYPE, c.NUMERIC_SCALE, c.IS_NULLABLE
               FROM information_schema.STATISTICS s
               JOIN information_schema.COLUMNS c
                 ON c.TABLE_SCHEMA = s.TABLE_SCHEMA AND c.TABLE_NAME = s.TABLE_NAME AND c.COLUMN_NAME = s.COLUMN_NAME
              WHERE $sWhere
                AND s.NON_UNIQUE = 0
              ORDER BY s.TABLE_NAME, s.INDEX_NAME = 'PRIMARY' DESC, s.INDEX_NAME, s.SEQ_IN_INDEX",
            $params
        ) as $row) {
            $type  = \strtolower((string) $row['DATA_TYPE']);
            $param = '?';
            if (\in_array($type, self::INTEGER_TYPES, true)) {
                $param = 'CAST(? AS DECIMAL(65,0))';
            } elseif ($type === 'decimal' || $type === 'numeric') {
                $param = 'CAST(? AS DECIMAL(65,' . \min(30, (int) $row['NUMERIC_SCALE']) . '))';
            }
            $table = (string) $row['TABLE_NAME'];
            $index = (string) $row['INDEX_NAME'];
            $indexes[$table][$index]['columns'][(string) $row['COLUMN_NAME']] = $param;
            if (\strtoupper((string) $row['IS_NULLABLE']) === 'YES') {
                $indexes[$table][$index]['nullable'] = true;
            }
        }
        // The key of each table: PRIMARY, else the unique key of fewest
        // columns, all NOT NULL (a NULL is never equal to itself).
        $keys     = [];
        $keyNames = [];
        foreach ($indexes as $table => $list) {
            $best = null;
            foreach ($list as $index => $info) {
                $index = (string) $index;
                if ($index === 'PRIMARY') {
                    $best = $index;
                    break;
                }
                if (!empty($info['nullable'])) {
                    continue;
                }
                if ($best === null || \count($info['columns']) < \count($list[$best]['columns'])) {
                    $best = $index;
                }
            }
            if ($best !== null) {
                $keys[(string) $table]     = $list[$best]['columns'];
                $keyNames[(string) $table] = $best;
            }
        }

        $types = \array_merge(self::TEXT_TYPES, $binary ? self::BINARY_TYPES : []);
        $cols  = [];
        foreach ($this->db->select(
            "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, IFNULL(CHARACTER_SET_NAME, '') AS CHARSET, EXTRA,
                    CHARACTER_MAXIMUM_LENGTH AS MAX_CHARS, CHARACTER_OCTET_LENGTH AS MAX_BYTES
               FROM information_schema.COLUMNS
              WHERE $where AND DATA_TYPE IN ('" . \implode("','", $types) . "')
              ORDER BY TABLE_NAME, ORDINAL_POSITION",
            $params
        ) as $row) {
            $table = (string) $row['TABLE_NAME'];
            $name  = (string) $row['COLUMN_NAME'];
            // MySQL writes « VIRTUAL GENERATED » or « STORED GENERATED »,
            // MariaDB « VIRTUAL », « PERSISTENT » or « STORED »: an UPDATE of
            // one is refused.
            $extra = \strtoupper((string) $row['EXTRA']);
            if (\strpos($extra, 'GENERATED') !== false || \in_array($extra, ['VIRTUAL', 'PERSISTENT', 'STORED'], true)) {
                continue;
            }
            if (isset($keys[$table][$name])) {
                continue;
            }
            $type    = \strtolower((string) $row['DATA_TYPE']);
            $isBin   = \in_array($type, self::BINARY_TYPES, true);
            $charset = $isBin ? 'binary' : \strtolower((string) $row['CHARSET']);
            // The longest value the column takes: characters for (var)char and
            // (var)binary, bytes for the text and blob types, none for json.
            $fixed = \in_array($type, ['char', 'varchar', 'binary', 'varbinary'], true);
            $cols[$table][] = [
                'name'      => $name,
                'type'      => $type,
                'charset'   => $charset,
                'mode'      => $isBin ? 'bytes' : self::mode($charset),
                'limit'     => $type === 'json' ? 0 : (int) ($fixed ? $row['MAX_CHARS'] : $row['MAX_BYTES']),
                'limitUnit' => $fixed ? 'chars' : 'bytes',
            ];
        }

        $out = [];
        foreach ($tables as $row) {
            $name = (string) $row['TABLE_NAME'];
            if (!self::validIdentifier($name)) {
                continue;
            }
            $out[] = [
                'name'      => $name,
                'rows'      => (int) ($row['TABLE_ROWS'] ?? 0),
                'size'      => (int) ($row['SIZE_BYTES'] ?? 0),
                'engine'    => (string) ($row['ENGINE'] ?? ''),
                'pk'        => \array_map('strval', \array_keys($keys[$name] ?? [])),
                'keyName'   => $keyNames[$name] ?? '',
                'keyParams' => \array_values($keys[$name] ?? []),
                'columns'   => $cols[$name] ?? [],
            ];
        }
        return $out;
    }
}
