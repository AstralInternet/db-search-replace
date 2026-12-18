<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * The search and replace pairs of a run, prepared once for the millions of
 * values it reads. Pairs apply one after the other, in their order (a later
 * pair sees what an earlier one wrote); each pair applies in ONE pass: at
 * each place of the text the longest of its forms wins, and what it wrote is
 * never read again by that pair.
 *
 * Literal pairs (the default) are applied in every form their text takes in
 * a database:
 *   raw              https://old.com
 *   JSON-escaped     https:\/\/old.com and caf\u00e9 for café (json_encode(),
 *                    WordPress), with or without the slashes and the non-ASCII
 *                    escaped
 *   block attribute  the JSON of a WordPress block comment, where « -- », « < »,
 *                    « > », « & » and « \" » are written \u002d\u002d, \u003c, \u003e,
 *                    \u0026 and \u0022 (serialize_block_attributes())
 * The pass reads JSON escapes whole: a search never starts inside one
 * (« /blog » never matches the « /blog » of « \/blog », « 2019 » never the
 * « 2019 » of « \u2019 »). In a JSON document, the replacement is written in
 * the document's own escaping (applyJsonText()).
 *
 * A value mayMatch() when any form, or the form a JSON text nested in another
 * JSON text takes (https:\\\/\\\/old.com), appears in it: a value that holds
 * none is left at once, without being decoded. needles() are the same forms,
 * for the run's SQL filter (only the rows holding one are read).
 *
 * The Domain mode (domain()) is one pair of a kind of its own: the URLs of a
 * host (DomainVariants), matched only where the host ends, rewritten in one
 * pass. hostPairs() is its form for a column that holds bare host names
 * (WordPress multisite's wp_blogs.domain and wp_site.domain).
 *
 * jsonTextSafe() says whether the pairs can be applied to a JSON document as
 * text, which keeps every other byte of it (JsonValue): each search holds a
 * character that never appears outside a JSON string, so a match always lies
 * inside a string or a key.
 *
 * Regular expressions (regex mode): each search is a PCRE pattern with its
 * delimiters (/old\.com/i), each replacement a preg_replace() replacement
 * ($1 allowed). They apply to text, and to the decoded strings of a
 * serialized or JSON value, never to its structure. There is no quick filter
 * in this mode: every value of every row is read.
 *
 * Limits (MAX_PAIRS, MAX_TEXT, MAX_PATTERN): a compiled pattern stays in each
 * PHP process's cache, outside memory_limit.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class Pairs
{
    /** Pairs a run takes at most. */
    public const MAX_PAIRS = 100;

    /** The longest search or replacement, in bytes. */
    public const MAX_TEXT = 65536;

    /** The longest regular expression, in bytes. */
    public const MAX_PATTERN = 2048;

    /** Every character a JSON document may hold outside its strings. */
    private const STRUCT_CHARS = "0123456789+-.eEtrufalsn{}[]:, \t\r\n";

    /** What WordPress's serialize_block_attributes() escapes in the JSON of a block comment. */
    private const BLOCK_ESCAPES = ['--' => '\\u002d\\u002d', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', '\\"' => '\\u0022'];

    /** The json_encode() flags a search is looked for with. */
    private const FLAGS = [0, \JSON_UNESCAPED_UNICODE, \JSON_UNESCAPED_SLASHES, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE];

    /** @var array<int, array{0: string, 1: string}> */
    private array $pairs = [];

    private bool $regex;

    /** True when the keys of serialized arrays and objects are rewritten too. */
    private bool $keys;

    /** @var ?array<string, mixed> DomainVariants::generate()'s answer, in the Domain mode */
    private ?array $domain = null;

    /** True for hostPairs(): whole values that are a host name. */
    private bool $hostOnly = false;

    /** @var array<int, array<string, string>> per literal pair: each form it takes in text => its replacement */
    private array $textMaps = [];

    /**
     * @var array<int, array{forms: array<string, array{0: ?int, 1: ?int}>, r: array<int, string>}>
     *      per literal pair: the forms it takes inside a JSON string, each with the escaping it
     *      shows (slashes, non-ASCII; null when it shows none), and the replacement in each escaping
     */
    private array $jsonSets = [];

    /** @var array<string, true> */
    private array $needleSet = [];

    /** @var string[] what mayMatch() looks for */
    private array $needles = [];

    private bool $jsonTextSafe = true;

    /** The Domain mode's patterns: in text, and in a JSON document. */
    private string $domainText = '';
    private string $domainJson = '';

    /**
     * @param array<int, mixed> $pairs [search, replace] in the order they apply.
     *        A pair with an empty search, or (literal) that changes nothing, is dropped.
     * @param bool $keys rewrite the keys of serialized arrays and objects too (by default
     *        they are kept, as a program looks them up, and a key holding a search is reported)
     * @throws \InvalidArgumentException a pattern that is not a valid regular expression,
     *         a text that is not UTF-8, or too many or too long pairs
     */
    public function __construct(array $pairs, bool $regex = false, bool $keys = false)
    {
        $this->regex = $regex;
        $this->keys  = $keys;
        if (\count($pairs) > self::MAX_PAIRS) {
            throw new \InvalidArgumentException('At most ' . self::MAX_PAIRS . ' pairs in one run.');
        }
        foreach ($pairs as $p) {
            if (!\is_array($p) || !isset($p[0], $p[1]) || !\is_string($p[0]) || !\is_string($p[1]) || $p[0] === '') {
                continue;
            }
            if (!$regex && $p[0] === $p[1]) {
                continue;
            }
            if (\strlen($p[0]) > self::MAX_TEXT || \strlen($p[1]) > self::MAX_TEXT) {
                throw new \InvalidArgumentException('A search or a replacement is longer than ' . (self::MAX_TEXT >> 10) . ' KB.');
            }
            if (\preg_match('//u', $p[0]) !== 1 || \preg_match('//u', $p[1]) !== 1) {
                throw new \InvalidArgumentException('A search or a replacement is not UTF-8 text.');
            }
            if ($regex && \strlen($p[0]) > self::MAX_PATTERN) {
                throw new \InvalidArgumentException('A regular expression is longer than ' . self::MAX_PATTERN . ' bytes.');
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
        foreach ($this->pairs as [$s, $r]) {
            $this->addLiteral($s, $r);
        }
        $this->needles = self::keys($this->needleSet);
    }

    /**
     * The Domain mode: the URLs of DomainVariants::generate()'s old host made
     * into the new one, in one pass, only where the old host ends.
     *
     * @param array<string, mixed> $generated DomainVariants::generate()'s answer
     */
    public static function domain(array $generated, bool $keys = false): self
    {
        $p          = new self([], false, $keys);
        $p->domain  = $generated;
        $p->pairs   = $generated['pairs'];
        $old        = (string) $generated['old'];
        $hosts      = [\preg_quote($old, '~')];
        $block      = \strtr($old, ['--' => '\\u002d\\u002d']);
        if ($block !== $old) {
            $hosts[] = \preg_quote($block, '~');
        }
        // A label before the host: www. only, or (subdomains) any; each label read whole.
        $sub = empty($generated['subdomains']) ? '(?<sub>www\.)?' : '(?<sub>(?:[A-Za-z0-9_-]++\.)+)?';
        $url = '(?<scheme>https?:)?(?<sl>//|\\\\/\\\\/)' . $sub . '(?<host>' . \implode('|', $hosts) . ')'
            . '(?![A-Za-z0-9_-]|\.[A-Za-z0-9]|\\\\u002d)';
        // A JSON escape is read whole, so a URL never starts inside one.
        $p->domainText = '~' . $url . '|\\\\(?:u[0-9a-fA-F]{4}|/)~';
        $p->domainJson = '~' . $url . '|\\\\(?:u[0-9a-fA-F]{4}|.)~s';

        // Needles: each URL form, slashes raw, JSON-escaped, and escaped twice (JSON in JSON).
        foreach ([$old, $block] as $host) {
            foreach (['//', '\\/\\/', '\\\\\\/\\\\\\/'] as $slashes) {
                $p->needleSet[$slashes . $host]          = true;
                $p->needleSet[$slashes . 'www.' . $host] = true;
            }
            if (!empty($generated['subdomains'])) {
                $p->needleSet['.' . $host] = true;
            }
        }
        $p->needles = self::keys($p->needleSet);
        return $p;
    }

    /**
     * The Domain mode for a column that holds bare host names (« old.com »,
     * « www.old.com », with the subdomains option « shop.old.com »): a value
     * that is exactly one becomes the new host. Null outside the Domain mode.
     */
    public function hostPairs(): ?self
    {
        if ($this->domain === null) {
            return null;
        }
        $p               = new self([], false, false);
        $p->domain       = $this->domain;
        $p->pairs        = [[(string) $this->domain['old'], (string) $this->domain['hostForApex']]];
        $p->hostOnly     = true;
        $p->jsonTextSafe = false;
        $p->needles      = [(string) $this->domain['old']];
        return $p;
    }

    /**
     * The pairs of a form, as the page and the command line send them:
     *   mode      'text' (pairs, regex) or 'domain' (domainFrom, domainTo, https, www, subdomains)
     *   pairs     [[search, replace], …]
     *   regex     bool
     *   domainFrom, domainTo, https (bool, default true), www ('preserve', 'www', 'apex'),
     *   subdomains (bool: the old domain's subdomains too)
     *   keys      bool: rewrite the keys of serialized values too (both modes)
     *
     * @param array<string, mixed> $in
     * @throws \InvalidArgumentException nothing to search for, or a bad pattern or domain
     */
    public static function fromInput(array $in): self
    {
        if (($in['mode'] ?? 'text') === 'domain') {
            return self::domain(DomainVariants::generate(
                (string) ($in['domainFrom'] ?? ''),
                (string) ($in['domainTo'] ?? ''),
                !isset($in['https']) || (bool) $in['https'],
                (string) ($in['www'] ?? DomainVariants::WWW_PRESERVE),
                !empty($in['subdomains'])
            ), !empty($in['keys']));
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
        return $this->pairs === [] && $this->domain === null;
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

    /** True in the Domain mode (hostPairs() included). */
    public function isDomain(): bool
    {
        return $this->domain !== null;
    }

    /** @return ?array<string, mixed> the Domain mode's settings (DomainVariants::generate()), null in the Text mode */
    public function domainSettings(): ?array
    {
        return $this->domain;
    }

    /**
     * The pairs as given (after the drops); in the Domain mode the six URL
     * forms, and the subdomains' when asked: what a run shows.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function pairs(): array
    {
        if ($this->domain !== null && !$this->hostOnly && !empty($this->domain['subdomains'])) {
            return \array_merge($this->pairs, [['//*.' . $this->domain['old'], '//*.' . $this->domain['new']]]);
        }
        return $this->pairs;
    }

    /** True when a JSON document can take the pairs as text (see the header). */
    public function jsonTextSafe(): bool
    {
        return $this->jsonTextSafe;
    }

    /**
     * True when running the pairs twice gives the same as once: applied to
     * each replacement, they change nothing (« old.com » → « old.com.au » in
     * the Text mode would grow at each run; the Domain mode stops at the end
     * of a host, so its URLs do not). Unknown, so false, for regular
     * expressions.
     */
    public function idempotent(): bool
    {
        if ($this->regex) {
            return false;
        }
        $targets = \array_column($this->pairs, 1);
        if ($this->domain !== null && !empty($this->domain['subdomains'])) {
            $targets[] = 'https://sub.' . $this->domain['new'];
        }
        foreach ($targets as $r) {
            $again = $this->apply((string) $r);
            if ($again === null || $again !== $r) {
                return false;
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
        if ($this->regex) {
            foreach ($this->pairs as [$pattern]) {
                if (@\preg_match($pattern, $s) === 1) {
                    return true;
                }
            }
            return false;
        }
        if (!$this->mayMatch($s)) {
            return false;
        }
        if ($this->domain === null) {
            return true;
        }
        $new = $this->apply($s);
        return $new === null || $new !== $s;
    }

    /**
     * Apply the pairs to a text (a plain value or a decoded string): literal
     * pairs in all their forms, the Domain mode's URLs, or each regular
     * expression in turn. Null when a pattern failed on this text (too much
     * backtracking, a text that is not UTF-8 for a /u pattern): it is then
     * left as it is.
     */
    public function apply(string $s): ?string
    {
        if ($this->regex) {
            foreach ($this->pairs as [$pattern, $replacement]) {
                $s = @\preg_replace($pattern, $replacement, $s);
                if (!\is_string($s)) {
                    return null;
                }
            }
            return $s;
        }
        if ($this->hostOnly) {
            return $this->applyHost($s);
        }
        if ($this->domain !== null) {
            return $this->applyDomain($s, false);
        }
        foreach ($this->textMaps as $map) {
            if (self::holdsOne($s, $map)) {
                $s = \strtr($s, $map + self::textEscapes($s));
            }
        }
        return $s;
    }

    /**
     * Apply the pairs to a JSON document as text (literal pairs, Domain mode):
     * the forms a search takes inside a JSON string, each replaced by the
     * replacement written the same way (slashes and non-ASCII escaped or not,
     * as the match shows, else as the document does). Escapes are read whole.
     * Null when the Domain mode's pattern failed on this text.
     */
    public function applyJsonText(string $s): ?string
    {
        if ($this->domain !== null) {
            return $this->hostOnly ? $s : $this->applyDomain($s, true);
        }
        [$docSlash, $docUni] = self::documentStyle($s);
        foreach ($this->jsonSets as $set) {
            $map = [];
            foreach ($set['forms'] as $form => [$slash, $uni]) {
                $form = (string) $form;
                if (\strpos($s, $form) !== false) {
                    $map[$form] = $set['r'][($slash ?? $docSlash) | ($uni ?? $docUni)];
                }
            }
            if ($map !== []) {
                $s = \strtr($s, $map + self::jsonEscapes($s));
            }
        }
        return $s;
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
     * The Domain mode is ASCII.
     *
     * @return array{0: Pairs, 1: array<int, array{0: string, 1: string}>}
     */
    public function asciiOnly(): array
    {
        if ($this->domain !== null) {
            return [$this, []];
        }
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

    /** One literal pair: its forms in text and in JSON, and its needles. */
    private function addLiteral(string $s, string $r): void
    {
        if (\strspn($s, self::STRUCT_CHARS) === \strlen($s)) {
            $this->jsonTextSafe = false;
        }

        // Text: the raw form first (it wins a tie), then the escaped ones.
        $map = [$s => $r];
        foreach (self::FLAGS as $flags) {
            $fs = self::jsonForm($s, $flags);
            $fr = self::jsonForm($r, $flags);
            if ($fs !== null && $fr !== null && $fs !== '' && !isset($map[$fs])) {
                $map[$fs] = $fr;
            }
        }
        $bs = self::blockForm($s);
        $br = self::blockForm($r);
        if ($bs !== null && $br !== null && $bs !== '' && !isset($map[$bs])) {
            $map[$bs] = $br;
        }
        $this->textMaps[] = $map;
        foreach (\array_keys($map) as $form) {
            $this->needleSet[(string) $form] = true;
        }

        // JSON: the forms that can stand inside a JSON string, each with the
        // escaping it shows (null: it shows none, the document decides).
        $slash = \strpos($s, '/') !== false;
        $uni   = \preg_match('/[\x80-\xFF]/', $s) === 1;
        $forms = [];
        if (self::plainJsonSafe($s)) {
            $forms[$s] = [$slash ? \JSON_UNESCAPED_SLASHES : null, $uni ? \JSON_UNESCAPED_UNICODE : null];
        }
        foreach (self::FLAGS as $flags) {
            $fs = self::jsonForm($s, $flags);
            if ($fs === null || $fs === '' || isset($forms[$fs])) {
                continue;
            }
            $forms[$fs] = [$slash ? $flags & \JSON_UNESCAPED_SLASHES : null, $uni ? $flags & \JSON_UNESCAPED_UNICODE : null];
        }
        $rs = [];
        foreach (self::FLAGS as $flags) {
            $rs[$flags] = (string) self::jsonForm($r, $flags);
        }
        $this->jsonSets[] = ['forms' => $forms, 'r' => $rs];

        // A JSON text inside a JSON string: each form escaped again.
        foreach (\array_keys($forms) as $fs) {
            foreach ([0, \JSON_UNESCAPED_SLASHES] as $flags) {
                $twice = self::jsonForm((string) $fs, $flags);
                if ($twice !== null && $twice !== '') {
                    $this->needleSet[$twice] = true;
                }
            }
        }
    }

    /** The Domain mode on a text ($json: a JSON document, where every escape is read whole). */
    private function applyDomain(string $s, bool $json): ?string
    {
        $d   = $this->domain;
        $out = @\preg_replace_callback($json ? $this->domainJson : $this->domainText, static function (array $m) use ($d): string {
            $host = $m['host'] ?? '';
            if ($host === '') {
                return $m[0];
            }
            $sub = $m['sub'] ?? '';
            if ($sub === 'www.') {
                $target = (string) $d['hostForWww'];
            } elseif ($sub === '') {
                $target = (string) $d['hostForApex'];
            } else {
                $target = $sub . $d['new'];
            }
            if ($host !== $d['old']) {
                $target = \strtr($target, ['--' => '\\u002d\\u002d']);
            }
            $scheme = $m['scheme'] ?? '';
            if ($scheme === 'http:') {
                $scheme = \rtrim((string) $d['httpTarget'], '/');
            }
            return $scheme . $m['sl'] . $target;
        }, $s);
        return \is_string($out) ? $out : null;
    }

    /** hostPairs(): a value that is exactly a host of the old domain. */
    private function applyHost(string $s): string
    {
        $d   = $this->domain;
        $old = (string) $d['old'];
        if ($s === $old) {
            return (string) $d['hostForApex'];
        }
        if ($s === 'www.' . $old) {
            return (string) $d['hostForWww'];
        }
        $tail = '.' . $old;
        if (!empty($d['subdomains']) && \strlen($s) > \strlen($tail) && \substr($s, -\strlen($tail)) === $tail
            && \preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/', \substr($s, 0, -\strlen($tail))) === 1) {
            return \substr($s, 0, -\strlen($old)) . $d['new'];
        }
        return $s;
    }

    /** True when $s holds one of the forms of $map. */
    private static function holdsOne(string $s, array $map): bool
    {
        foreach ($map as $form => $ignored) {
            if (\strpos($s, (string) $form) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The JSON escapes of a text read whole by a pass (they map to
     * themselves): « \/ » and the \uXXXX it holds. Other backslashes of a
     * plain text (a Windows path) are its own characters.
     *
     * @return array<string, string>
     */
    private static function textEscapes(string $s): array
    {
        $out = ['\\/' => '\\/'];
        if (\strpos($s, '\\u') !== false && \preg_match_all('/\\\\u[0-9a-fA-F]{4}/', $s, $m) > 0) {
            foreach ($m[0] as $e) {
                $out[$e] = $e;
            }
        }
        return $out;
    }

    /**
     * Every escape of a JSON document, read whole by a pass.
     *
     * @return array<string, string>
     */
    private static function jsonEscapes(string $s): array
    {
        $out = [];
        foreach (['\\"', '\\\\', '\\/', '\\b', '\\f', '\\n', '\\r', '\\t'] as $e) {
            $out[$e] = $e;
        }
        if (\strpos($s, '\\u') !== false && \preg_match_all('/\\\\u[0-9a-fA-F]{4}/', $s, $m) > 0) {
            foreach ($m[0] as $e) {
                $out[$e] = $e;
            }
        }
        return $out;
    }

    /**
     * How a JSON document escapes what a replacement may hold: its slashes
     * (JSON_UNESCAPED_SLASHES when it writes « / » and never « \/ ») and its
     * non-ASCII (JSON_UNESCAPED_UNICODE when it holds raw UTF-8); json_encode()'s
     * default when it shows neither.
     *
     * @return array{0: int, 1: int}
     */
    private static function documentStyle(string $s): array
    {
        $slash = \strpos($s, '\\/') === false && \strpos($s, '/') !== false ? \JSON_UNESCAPED_SLASHES : 0;
        $uni   = \preg_match('/[\x80-\xFF]/', $s) === 1 ? \JSON_UNESCAPED_UNICODE : 0;
        return [$slash, $uni];
    }

    /**
     * @param array<array-key, mixed> $set
     * @return string[] the keys, as strings (a numeric search became an int key)
     */
    private static function keys(array $set): array
    {
        return \array_map('strval', \array_keys($set));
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
     * $flags: slashes escaped, and non-ASCII escaped unless the flags say
     * otherwise. Null when $s is not valid UTF-8.
     */
    private static function jsonForm(string $s, int $flags): ?string
    {
        $json = \json_encode($s, $flags);
        return $json === false ? null : \substr($json, 1, -1);
    }

    /** $s as it reads in the JSON of a WordPress block comment (serialize_block_attributes()). */
    private static function blockForm(string $s): ?string
    {
        $json = self::jsonForm($s, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        return $json === null ? null : \strtr($json, self::BLOCK_ESCAPES);
    }

    /** True when $s can go raw into a JSON string: no quote, backslash or control character. */
    private static function plainJsonSafe(string $s): bool
    {
        return \preg_match('/["\\\\\x00-\x1F]/', $s) !== 1;
    }
}
