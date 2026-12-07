<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * The Domain mode: an old and a new domain made into the URL pairs a run
 * applies. A database holds a site's URLs in six forms, searched in this
 * order:
 *   https://www.old.com   http://www.old.com   //www.old.com
 *   https://old.com       http://old.com       //old.com
 * The order matters: a longer form goes before the shorter one it contains,
 * or //old.com would eat into https://old.com first.
 *
 * Only the TARGET side changes with the options:
 *   force HTTPS (on by default)  http:// sources become https://
 *   www mode                     preserve (www stays www, apex stays apex),
 *                                www (every URL to www.<new>), apex (no www.)
 * Old and new may be the same domain with a www mode or HTTPS: that
 * normalizes a site. A pair that changes nothing is dropped; none left is
 * an error.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class DomainVariants
{
    /** Keep each URL's www (the default). */
    public const WWW_PRESERVE = 'preserve';

    /** Every target host becomes www.<new>. */
    public const WWW_FORCE = 'www';

    /** Every target host becomes <new>, without www. */
    public const WWW_STRIP = 'apex';

    /**
     * The pairs for $oldDomain → $newDomain.
     *
     * @return array{pairs: array<int, array{0: string, 1: string}>, old: string, new: string,
     *         https: bool, www: string}
     * @throws \InvalidArgumentException a missing or malformed domain, or nothing to change
     */
    public static function generate(string $oldDomain, string $newDomain, bool $forceHttps = true, string $wwwMode = self::WWW_PRESERVE): array
    {
        $old     = self::normalize($oldDomain);
        $new     = self::normalize($newDomain);
        $wwwMode = self::normalizeWwwMode($wwwMode);

        if ($old === '' || $new === '') {
            throw new \InvalidArgumentException('Enter both the old and the new domain.');
        }
        if (!self::plausible($old) || !self::plausible($new)) {
            throw new \InvalidArgumentException('A domain looks malformed: enter a bare host name, such as example.com.');
        }

        switch ($wwwMode) {
            case self::WWW_FORCE:
                $hostForWww  = 'www.' . $new;
                $hostForApex = 'www.' . $new;
                break;
            case self::WWW_STRIP:
                $hostForWww  = $new;
                $hostForApex = $new;
                break;
            default:
                $hostForWww  = 'www.' . $new;
                $hostForApex = $new;
        }
        // Only the http:// sources depend on force HTTPS; // stays relative.
        $http = $forceHttps ? 'https://' : 'http://';

        $pairs = [
            ['https://www.' . $old, 'https://' . $hostForWww],
            ['http://www.' . $old, $http . $hostForWww],
            ['//www.' . $old, '//' . $hostForWww],
            ['https://' . $old, 'https://' . $hostForApex],
            ['http://' . $old, $http . $hostForApex],
            ['//' . $old, '//' . $hostForApex],
        ];
        $pairs = \array_values(\array_filter($pairs, static function (array $p): bool {
            return $p[0] !== $p[1];
        }));
        if ($pairs === []) {
            throw new \InvalidArgumentException($old === $new
                ? 'The old and the new domain are the same and nothing else changes: tick « Force HTTPS » or pick a www option to normalize a site.'
                : 'These settings change nothing.');
        }

        return ['pairs' => $pairs, 'old' => $old, 'new' => $new, 'https' => $forceHttps, 'www' => $wwwMode];
    }

    /** One of the three www modes; anything else is preserve, the one that changes least. */
    public static function normalizeWwwMode(string $mode): string
    {
        $mode = \strtolower(\trim($mode));
        if ($mode === 'keep') {
            return self::WWW_PRESERVE;
        }
        return $mode === self::WWW_FORCE || $mode === self::WWW_STRIP ? $mode : self::WWW_PRESERVE;
    }

    /**
     * A domain as typed or pasted (« https://www.Old.com/blog ») brought to its
     * bare host (« old.com »): no scheme, no www., no path, lower case. A port
     * stays (« localhost:8080 », a copy made on a workstation).
     */
    public static function normalize(string $raw): string
    {
        $s = \trim($raw);
        if ($s === '') {
            return '';
        }
        $s = (string) \preg_replace('#^(https?:)?//#i', '', $s);
        $s = (string) \preg_replace('#^www\.#i', '', $s);
        $cut = \strcspn($s, '/?#');
        $s   = \substr($s, 0, $cut);
        return \strtolower(\rtrim($s, '.'));
    }

    /**
     * A loose check: letters, digits, dots, hyphens and underscores (punycode
     * and one-label intranet names pass), an optional :port, 253 characters
     * at most.
     */
    private static function plausible(string $d): bool
    {
        return \strlen($d) <= 253 && \preg_match('/^[a-z0-9._-]+(:\d{1,5})?$/i', $d) === 1;
    }
}
