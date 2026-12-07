<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * The search and replace pairs of a run, prepared once for the millions of
 * values it reads. Pairs apply in their order: put a longer search before a
 * shorter one it contains (DomainVariants emits them so).
 *
 * Literal pairs (the default) are applied in every form their text takes in
 * a database:
 *   raw              https://old.com
 *   JSON-escaped     https:\/\/old.com (and café for café): what
 *                    json_encode() and WordPress write by default
 * and a value mayMatch() when any of those, or the form a JSON text nested in
 * another JSON text takes (https:\\\/\\\/old.com), appears in it: a value
 * that holds none is left at once, without being decoded. needles() are the
 * same forms, for the run's SQL filter (only the rows holding one are read).
 *
 * jsonTextSafe() says whether the pairs can be applied to a JSON document as
 * text, which keeps every other byte of it (JsonValue): each search holds a
 * character that never appears outside a JSON string, so a match always lies
 * inside a string or a key; and the raw forms carry no quote, backslash or
 * control character.
 *
 * Regular expressions (regex mode): each search is a PCRE pattern with its
 * delimiters (/old\.com/i), each replacement a preg_replace() replacement
 * ($1 allowed). They apply to text, and to the decoded strings of a
 * serialized or JSON value, never to its structure. There is no quick filter
 * in this mode: every value of every row is read.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class Pairs
{
    /** Every character a JSON document may hold outside its strings. */
    private const STRUCT_CHARS = "0123456789+-.eEtrufalsn{}[]:, \t\r\n";

    /** @var array<int, array{0: string, 1: string}> */
    private array $pairs = [];

    private bool $regex;

    /** True when the keys of serialized arrays and objects are rewritten too. */
    private bool $keys;

    /** @var array{0: string[], 1: string[]} raw then escaped forms, for plain text */
    private array $textForms = [[], []];

    /** @var array{0: string[], 1: string[]} the forms that can go into a JSON document */
    private array $jsonForms = [[], []];

    /** @var string[] what mayMatch() looks for */
    private array $needles = [];

    private bool $jsonTextSafe = true;

    /**
     * @param array<int, mixed> $pairs [search, replace] in the order they apply.
     *        A pair with an empty search, or (literal) that changes nothing, is dropped.
     * @param bool $keys rewrite the keys of serialized arrays and objects too (by default
     *        they are kept, as a program looks them up, and a key holding a search is reported)
     * @throws \InvalidArgumentException a pattern that is not a valid regular expression,
     *         or a text that is not UTF-8
     */
    public function __construct(array $pairs, bool $regex = false, bool $keys = false)
    {
        $this->regex = $regex;
        $this->keys  = $keys;
        foreach ($pairs as $p) {
            if (!\is_array($p) || !isset($p[0], $p[1]) || !\is_string($p[0]) || !\is_string($p[1]) || $p[0] === '') {
                continue;
            }
            if (!$regex && $p[0] === $p[1]) {
                continue;
            }
            if (\preg_match('//u', $p[0] . $p[1]) !== 1) {
                throw new \InvalidArgumentException('A search or a replacement is not UTF-8 text.');
            }
            if ($regex && !self::validPattern($p[0])) {
                throw new \InvalidArgumentException('« ' . $p[0] . ' » is not a valid regular expression. Write it with its delimiters, such as /old\.com/i.');
            }
            $this->pairs[] = [$p[0], $p[1]];
        }
        if ($regex) {
            $this->jsonTextSafe = false;
            return;
        }

        $needles = [];
        foreach ($this->pairs as [$s, $r]) {
            $plainSafe = self::plainJsonSafe($s) && self::plainJsonSafe($r);
            if (\strspn($s, self::STRUCT_CHARS) === \strlen($s)) {
                $this->jsonTextSafe = false;
            }
            $forms = [[$s, $r]];
            foreach ([0, \JSON_UNESCAPED_UNICODE] as $flag) {
                $fs = self::jsonForm($s, $flag);
                $fr = self::jsonForm($r, $flag);
                if ($fs !== null && $fr !== null) {
                    $forms[] = [$fs, $fr];
                }
            }
            $seen = [];
            foreach ($forms as $i => [$fs, $fr]) {
                if (isset($seen[$fs])) {
                    continue;
                }
                $seen[$fs] = true;
                $this->textForms[0][] = $fs;
                $this->textForms[1][] = $fr;
                if ($i > 0 || $plainSafe) {
                    $this->jsonForms[0][] = $fs;
                    $this->jsonForms[1][] = $fr;
                }
                $needles[$fs] = true;
            }
            // A JSON text inside a JSON string: the escaped form escaped again.
            $twice = self::jsonForm((string) self::jsonForm($s, 0), 0);
            if ($twice !== null && $twice !== '') {
                $needles[$twice] = true;
            }
        }
        // A numeric search (« 2023 ») became an int key: back to strings.
        $this->needles = \array_map('strval', \array_keys($needles));
    }

    /**
     * The pairs of a form, as the page and the command line send them:
     *   mode      'text' (pairs, regex) or 'domain' (domainFrom, domainTo, https, www)
     *   pairs     [[search, replace], …]
     *   regex     bool
     *   domainFrom, domainTo, https (bool, default true), www ('preserve', 'www', 'apex')
     *   keys      bool: rewrite the keys of serialized values too (both modes)
     *
     * @param array<string, mixed> $in
     * @throws \InvalidArgumentException nothing to search for, or a bad pattern or domain
     */
    public static function fromInput(array $in): self
    {
        if (($in['mode'] ?? 'text') === 'domain') {
            $v = DomainVariants::generate(
                (string) ($in['domainFrom'] ?? ''),
                (string) ($in['domainTo'] ?? ''),
                !isset($in['https']) || (bool) $in['https'],
                (string) ($in['www'] ?? DomainVariants::WWW_PRESERVE)
            );
            return new self($v['pairs'], false, !empty($in['keys']));
        }
        $list = [];
        foreach ((array) ($in['pairs'] ?? []) as $p) {
            if (\is_array($p)) {
                $list[] = [(string) ($p[0] ?? ''), (string) ($p[1] ?? '')];
            }
        }
        $pairs = new self($list, !empty($in['regex']), !empty($in['keys']));
        if ($pairs->isEmpty()) {
            throw new \InvalidArgumentException(
                $list === [] || \trim((string) ($list[0][0] ?? '')) === ''
                    ? 'Enter the text to search for.'
                    : 'Each search is the same as its replacement: there is nothing to do.'
            );
        }
        return $pairs;
    }

    /** True when there is nothing to apply. */
    public function isEmpty(): bool
    {
        return $this->pairs === [];
    }

    /** True when the keys of serialized values are rewritten too. */
    public function rewritesKeys(): bool
    {
        return $this->keys;
    }

    /** True in regex mode. */
    public function isRegex(): bool
    {
        return $this->regex;
    }

    /** @return array<int, array{0: string, 1: string}> the pairs as given (after the drops) */
    public function pairs(): array
    {
        return $this->pairs;
    }

    /** True when a JSON document can take the pairs as text (see the header). */
    public function jsonTextSafe(): bool
    {
        return $this->jsonTextSafe;
    }

    /**
     * True when running the pairs twice gives the same as once: no
     * replacement holds a search (« old.com » → « old.com.au » would grow at
     * each run). Unknown, so false, for regular expressions.
     */
    public function idempotent(): bool
    {
        if ($this->regex) {
            return false;
        }
        foreach ($this->pairs as [, $r]) {
            foreach ($this->pairs as [$s]) {
                if (\strpos($r, $s) !== false) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * False when $s cannot hold a match (the quick filter of a value). Always
     * true for regular expressions, which are tried on each decoded string.
     */
    public function mayMatch(string $s): bool
    {
        if ($this->regex) {
            return true;
        }
        foreach ($this->needles as $needle) {
            if (\strpos($s, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * True when $s holds a match as it is: for a value left unchanged, says
     * whether it held something to replace.
     */
    public function matches(string $s): bool
    {
        if (!$this->regex) {
            return $this->mayMatch($s);
        }
        foreach ($this->pairs as [$pattern]) {
            if (@\preg_match($pattern, $s) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Apply the pairs to a text (a plain value or a decoded string): literal
     * pairs raw and escaped, or each regular expression in turn. Null when a
     * regular expression failed on this text (too much backtracking, a text
     * that is not UTF-8 for a /u pattern): it is then left as it is.
     */
    public function apply(string $s): ?string
    {
        if (!$this->regex) {
            return \str_replace($this->textForms[0], $this->textForms[1], $s);
        }
        foreach ($this->pairs as [$pattern, $replacement]) {
            $s = @\preg_replace($pattern, $replacement, $s);
            if (!\is_string($s)) {
                return null;
            }
        }
        return $s;
    }

    /** Apply the pairs to a JSON document as text: only the forms that keep it JSON (literal pairs). */
    public function applyJsonText(string $s): string
    {
        return \str_replace($this->jsonForms[0], $this->jsonForms[1], $s);
    }

    /**
     * What a row must hold for a run to read it (the SQL filter): the
     * searches in their raw and escaped forms. [] for regular expressions:
     * every row is read.
     *
     * @return string[]
     */
    public function needles(): array
    {
        return $this->regex ? [] : $this->needles;
    }

    /**
     * The pairs a column stored in another character set than UTF-8 can
     * take: the plain ASCII ones, the same bytes in every such set. The
     * others are returned second, for the run to say they were not applied.
     *
     * @return array{0: Pairs, 1: array<int, array{0: string, 1: string}>}
     */
    public function asciiOnly(): array
    {
        $keep = [];
        $drop = [];
        foreach ($this->pairs as $p) {
            if (\preg_match('/[\x80-\xFF]/', $p[0] . $p[1]) === 1) {
                $drop[] = $p;
            } else {
                $keep[] = $p;
            }
        }
        return [$drop === [] ? $this : new self($keep, $this->regex, $this->keys), $drop];
    }

    /** True when $pattern compiles. */
    private static function validPattern(string $pattern): bool
    {
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            return \preg_match($pattern, '') !== false;
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * $s as it reads inside a JSON string written by json_encode() with
     * $flags: slashes escaped, and non-ASCII escaped unless the flag says
     * otherwise. Null when $s is not valid UTF-8.
     */
    private static function jsonForm(string $s, int $flags): ?string
    {
        $json = \json_encode($s, $flags);
        return $json === false ? null : \substr($json, 1, -1);
    }

    /** True when $s can go raw into a JSON string: no quote, backslash or control character. */
    private static function plainJsonSafe(string $s): bool
    {
        return \preg_match('/["\\\\\x00-\x1F]/', $s) !== 1;
    }
}
