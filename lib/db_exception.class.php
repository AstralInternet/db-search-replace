<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * A refusal of the database, whatever the driver: MySQL's own message, and
 * its error number as the exception's code (0 when the driver gave none).
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class DbException extends \RuntimeException
{
    /**
     * Error numbers after which the connection cannot go on: the server has
     * gone away (2006), the connection was lost (2013), a packet was larger
     * than max_allowed_packet (1153). A run stops on them.
     */
    public const FATAL_ERRNOS = [2006, 2013, 1153];

    /** MySQL's error number, 0 when unknown. */
    public function errno(): int
    {
        return (int) $this->getCode();
    }

    /** True when the connection cannot be used any more (see FATAL_ERRNOS). */
    public function isFatal(): bool
    {
        return \in_array($this->errno(), self::FATAL_ERRNOS, true);
    }
}
