<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * The before and after snippets of « View changes ». A long value is cut
 * around its FIRST DIFFERENCE, not at its head: a change in the middle of a
 * serialized blob would otherwise be cut away and both sides would read the
 * same. Both snippets start at the same byte, so the page can mark what
 * changed by comparing them.
 *
 * Cuts fall between characters in a UTF-8 value, without mbstring. A latin1
 * column read as its bytes is shown as UTF-8; other bytes that are not UTF-8
 * are left for the JSON answer to replace (JSON_INVALID_UTF8_SUBSTITUTE).
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class Preview
{
    private int $max;

    /** @param int $max the longest snippet, in bytes (at least 40) */
    public function __construct(int $max = 240)
    {
        $this->max = \max(40, $max);
    }

    /**
     * Snippets of $before and $after around their first difference.
     *
     * @param string $charset the column's character set, when it was read as bytes
     * @return array{0: string, 1: string}
     */
    public function pair(string $before, string $after, string $charset = ''): array
    {
        if ($charset === 'latin1') {
            $before = self::latin1ToUtf8($before);
            $after  = self::latin1ToUtf8($after);
        }
        if (\strlen($before) <= $this->max && \strlen($after) <= $this->max) {
            return [$before, $after];
        }
        $start = \max(0, self::commonPrefix($before, $after) - \intdiv($this->max, 3));
        return [$this->cutAt($before, $start), $this->cutAt($after, $start)];
    }

    /** Up to $len bytes of $s from $start, never splitting a UTF-8 character when $utf8. */
    public static function cut(string $s, int $start, int $len, bool $utf8): string
    {
        [$begin, $end] = self::bounds($s, $start, $len, $utf8);
        return (string) \substr($s, $begin, $end - $begin);
    }

    /** ISO-8859-1 bytes as UTF-8, for display only. */
    public static function latin1ToUtf8(string $s): string
    {
        return (string) \preg_replace_callback('/[\x80-\xFF]/', static function (array $m): string {
            $b = \ord($m[0]);
            return \chr(0xC0 | ($b >> 6)) . \chr(0x80 | ($b & 0x3F));
        }, $s);
    }

    /** The length of what $a and $b start with in common, in bytes. */
    public static function commonPrefix(string $a, string $b): int
    {
        $n = \min(\strlen($a), \strlen($b));
        $i = 0;
        // 64 bytes at a time, then byte by byte.
        while ($i + 64 <= $n && \substr_compare($a, $b, $i, 64) === 0) {
            $i += 64;
        }
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }
        return $i;
    }

    /** $max bytes of $s from $start, with « … » where it was cut. */
    private function cutAt(string $s, int $start): string
    {
        $total = \strlen($s);
        if ($start >= $total) {
            $start = \max(0, $total - $this->max);
        }
        $utf8          = \preg_match('//u', $s) === 1;
        [$begin, $end] = self::bounds($s, $start, $this->max, $utf8);
        return ($begin > 0 ? '…' : '') . \substr($s, $begin, $end - $begin) . ($end < $total ? '…' : '');
    }

    /**
     * Where cut() starts and ends: in UTF-8 the start moves back to a
     * character's first byte, and the end stops before a character that
     * would not fit.
     *
     * @return array{0: int, 1: int}
     */
    private static function bounds(string $s, int $start, int $len, bool $utf8): array
    {
        $n     = \strlen($s);
        $start = \min(\max(0, $start), $n);
        if ($utf8) {
            while ($start > 0 && $start < $n && (\ord($s[$start]) & 0xC0) === 0x80) {
                $start--;
            }
        }
        $end = \min($n, $start + \max(0, $len));
        if ($utf8) {
            while ($end > $start && $end < $n && (\ord($s[$end]) & 0xC0) === 0x80) {
                $end--;
            }
        }
        return [$start, $end];
    }
}
