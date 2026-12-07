<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * What the engine needs from a MySQL / MariaDB connection, whatever the PHP
 * extension behind it: MysqliConnector (mysqli) or PdoConnector (pdo_mysql).
 * Database::connect() picks the one this PHP has.
 *
 * Every failure throws a DbException carrying MySQL's error number. Every
 * value comes back as a string (or null for SQL NULL), whatever the driver
 * and the PHP version, so the engine never meets an int where it expects
 * the bytes of a column.
 *
 * Parameters are bound to the « ? » placeholders in order: a string, an int
 * or null (SQL NULL).
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

interface Connector
{
    /** The driver's name: 'mysqli' or 'pdo'. */
    public function driver(): string;

    /** The server's version, as it gives it (« 10.6.18-MariaDB », « 8.0.36 »). */
    public function serverVersion(): string;

    /**
     * Run a query that returns rows and return them all.
     *
     * @param array<int, string|int|null> $params
     * @return array<int, array<string, ?string>>
     * @throws DbException
     */
    public function select(string $sql, array $params = []): array;

    /**
     * Run a statement that returns no rows; the number of rows it changed.
     *
     * @param array<int, string|int|null> $params
     * @throws DbException
     */
    public function execute(string $sql, array $params = []): int;

    /** @throws DbException */
    public function begin(): void;

    /** @throws DbException */
    public function commit(): void;

    /** @throws DbException */
    public function rollback(): void;

    /** Close the connection; the object cannot be used after it. */
    public function close(): void;
}
