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
 * They are applied in ONE pass (Pairs::domain()): at each place the longest
 * form wins, a URL written is never read again (old.com → old.com.au gives
 * old.com.au, never old.com.au.au), and a form only matches where the old
 * host ends: « old.com » leaves old.com.au, old.community.org and
 * old.com-shop.net alone. Their JSON-escaped (https:\/\/old.com) and
 * WordPress block-attribute (xn\u002d\u002d…) forms are found as well.
 * With the subdomains option, https://shop.old.com becomes
 * https://shop.new.com too.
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
     * The pairs are what a run shows; Pairs::domain() applies them in ONE pass
     * (a URL it wrote is never read again) and only where the old host ends
     * (« old.com » never matches « old.com.au » or « old.community.org »).
     *
     * @param bool $subdomains rewrite the subdomains of the old domain too
     *        (https://shop.old.com → https://shop.new.com)
     * @return array{pairs: array<int, array{0: string, 1: string}>, old: string, new: string,
     *         https: bool, www: string, subdomains: bool, hostForWww: string, hostForApex: string,
     *         httpTarget: string}
     * @throws \InvalidArgumentException a missing or malformed domain, a path, or nothing to change
     */
    public static function generate(string $oldDomain, string $newDomain, bool $forceHttps = true, string $wwwMode = self::WWW_PRESERVE, bool $subdomains = false): array
    {
        $old     = self::normalize($oldDomain);
        $new     = self::normalize($newDomain);
        $wwwMode = self::normalizeWwwMode($wwwMode);

        if ($old === '' || $new === '') {
            throw new \InvalidArgumentException('Enter both the old and the new domain.');
        }
        foreach ([$oldDomain, $newDomain] as $typed) {
            if (self::path($typed) !== '') {
                throw new \InvalidArgumentException('« ' . \trim($typed) . ' » holds a path: the Domain mode changes a host and keeps every path. '
                    . 'To move a site to another folder (/mysite → /), use the Text mode with the whole URLs, such as « https://old.com/mysite » → « https://new.com ».');
            }
        }
        if (!self::plausible($old) || !self::plausible($new)) {
            throw new \InvalidArgumentException('A domain looks malformed: enter a bare host name, such as example.com.');
        }
        if ($wwwMode !== self::WWW_FORCE && self::typedWithWww($newDomain)) {
            throw new \InvalidArgumentException('The new domain was typed with « www. »: pick « Always www. » (--www=www) to put www. on every URL, '
                . 'or type it without www. to keep each URL\'s own.');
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

        return [
            'pairs'       => $pairs,
            'old'         => $old,
            'new'         => $new,
            'https'       => $forceHttps,
            'www'         => $wwwMode,
            'subdomains'  => $subdomains,
            'hostForWww'  => $hostForWww,
            'hostForApex' => $hostForApex,
            'httpTarget'  => $http,
        ];
    }

    /** The path of a domain as typed (« http://localhost/mysite/ » → « /mysite/ »), '' for none or « / ». */
    public static function path(string $raw): string
    {
        $s    = (string) \preg_replace('#^(https?:)?//#i', '', \trim($raw));
        $cut  = \strcspn($s, '/?#');
        $rest = (string) \substr($s, $cut);
        return $rest === '/' ? '' : $rest;
    }

    /** True when a domain was typed with « www. » before a host that holds a dot (« www.new.com », not « www.com »). */
    private static function typedWithWww(string $raw): bool
    {
        $s = (string) \preg_replace('#^(https?:)?//#i', '', \trim($raw));
        return \preg_match('#^www\.[^./?\#]+\.#i', $s) === 1;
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
     * A domain as typed or pasted (« https://www.Old.com/ ») brought to its
     * bare host (« old.com »): no scheme, no www., no path, lower case. A port
     * stays (« localhost:8080 », a copy made on a workstation). « www. » is
     * only taken off a host that holds another dot: « www.com » stays.
     * generate() refuses a path (see path()).
     */
    public static function normalize(string $raw): string
    {
        $s = \trim($raw);
        if ($s === '') {
            return '';
        }
        $s = (string) \preg_replace('#^(https?:)?//#i', '', $s);
        $s = (string) \preg_replace('#^www\.(?=[^./?\#]+\.)#i', '', $s);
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
