<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * A JSON document (Gutenberg and Elementor data, plugin settings, json
 * columns): an object, a list, or a lone string (« "a:1:{…}" », what
 * json_encode(serialize(…)) writes). A leading UTF-8 byte order mark is kept.
 *
 * Decoding and encoding a document again changes more than the text asked
 * for: {} may become [], a big integer becomes 1.2e+19, spacing and escapes
 * change. So literal pairs are applied to the document as TEXT whenever that
 * is safe (Pairs::jsonTextSafe(): a match can only fall inside a string or a
 * key), in each form a search takes inside a JSON string, the replacement
 * escaped the same way, and every other byte stays. A rewrite that would
 * merge two keys of one object (http:// and https:// keys of the same page)
 * is not made: the value is left and listed (« key-collision »).
 *
 * Decoding is kept for what text cannot do: a string of the document that is
 * itself serialized (its lengths) or JSON (escaped twice), pairs a match of
 * which could fall outside a string (« 1 » → « 2 » would change numbers), and
 * regular expressions. The document is then rewritten through
 * ValueReplacer::walk() only when this PHP writes it back byte for byte
 * (compact or pretty-printed, slashes and Unicode escaped or not); otherwise
 * it is left as it is, reported as « json-unsafe ».
 *
 * Only a value that is not JSON at all (a syntax error: a shortcode such as
 * « [gallery ids=1] ») is plain text. A JSON document PHP refuses for another
 * reason — nested deeper than 512, a lone UTF-16 surrogate — is left and
 * listed, never rewritten as plain text. One holding bytes that are not UTF-8
 * (latin1 read as bytes) is read with those bytes set aside: the text route
 * still applies, the decoding one does not.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class JsonValue
{
    /** The UTF-8 byte order mark. */
    private const BOM = "\xEF\xBB\xBF";

    /** A string token of a JSON text (possessive: no backtracking on a long one). */
    private const STRING_TOKEN = '/"(?:[^"\\\\]++|\\\\.)*+"/s';

    /** True when $value looks like a JSON object, list or string (it may still not decode). */
    public static function looks(string $value): bool
    {
        $data = \trim(self::withoutBom($value));
        if (\strlen($data) < 2) {
            return false;
        }
        $first = $data[0];
        $last  = $data[\strlen($data) - 1];
        return ($first === '{' && $last === '}') || ($first === '[' && $last === ']') || ($first === '"' && $last === '"');
    }

    /**
     * Rewrite a $value that looks() like JSON.
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function replace(string $value, Pairs $pairs, int $depth): array
    {
        $bom = '';
        if (\strncmp($value, self::BOM, 3) === 0) {
            $bom   = self::BOM;
            $value = (string) \substr($value, 3);
        }
        $r = self::rewrite($value, $pairs, $depth);
        if ($bom !== '') {
            $r['value'] = $bom . $r['value'];
        }
        return $r;
    }

    /**
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    private static function rewrite(string $value, Pairs $pairs, int $depth): array
    {
        $lossy   = false;
        $decoded = \json_decode($value);
        $error   = \json_last_error();
        if ($error === \JSON_ERROR_INVALID_PROPERTY_NAME) {
            // A key starting with \u0000 (json_encode((array) $object)): fine as an array.
            $decoded = \json_decode($value, true);
            $error   = \json_last_error();
        }
        if ($error === \JSON_ERROR_UTF8) {
            $decoded = \json_decode($value, false, 512, \JSON_INVALID_UTF8_SUBSTITUTE);
            $error   = \json_last_error();
            $lossy   = true;
        }
        if ($error !== \JSON_ERROR_NONE) {
            if (\in_array($error, [\JSON_ERROR_SYNTAX, \JSON_ERROR_CTRL_CHAR, \JSON_ERROR_STATE_MISMATCH], true)) {
                return ValueReplacer::plain($value, $pairs);
            }
            return ValueReplacer::same($value, 'json-unsafe', self::tokenMatches($value, $pairs));
        }

        if ($pairs->jsonTextSafe() && !self::holdsNestedText($value, $pairs)) {
            $new = $pairs->applyJsonText($value);
            if ($new === null) {
                return ValueReplacer::same($value, 'json-unsafe', true);
            }
            if ($new === $value) {
                return ValueReplacer::same($value, 'json');
            }
            $after = \json_decode($new, \is_array($decoded), 512, $lossy ? \JSON_INVALID_UTF8_SUBSTITUTE : 0);
            if ($after === null && \json_last_error() !== \JSON_ERROR_NONE) {
                return ValueReplacer::same($value, 'json-unsafe', true);
            }
            // Two keys of one object made the same: one entry would be lost.
            if (self::members($after) < self::members($decoded)) {
                return ValueReplacer::same($value, 'key-collision', true);
            }
            return ['value' => $new, 'modified' => true, 'shape' => 'json', 'unsafe' => false];
        }

        if ($lossy) {
            // The bytes set aside cannot be written back by json_encode().
            return ValueReplacer::same($value, 'json-unsafe', self::tokenMatches($value, $pairs));
        }
        $flags = self::mirrorFlags($value, $decoded);
        if ($flags === null) {
            return ValueReplacer::same($value, 'json-unsafe', self::tokenMatches($value, $pairs));
        }
        $modified = false;
        $unsafe   = false;
        $walked   = ValueReplacer::walk($decoded, $pairs, $depth, $modified, $unsafe);
        if (!$modified) {
            return ValueReplacer::same($value, 'json', $unsafe);
        }
        $re = \json_encode($walked, $flags);
        if ($re === false) {
            return ValueReplacer::same($value, 'json-unsafe', true);
        }
        return ['value' => $re, 'modified' => true, 'shape' => 'json', 'unsafe' => $unsafe];
    }

    /** $value without its UTF-8 byte order mark. */
    private static function withoutBom(string $value): string
    {
        return \strncmp($value, self::BOM, 3) === 0 ? (string) \substr($value, 3) : $value;
    }

    /**
     * The json_encode() flags that write $decoded back as $value byte for
     * byte, or null when none does. Tried: slashes raw only when $value has
     * a « / » and no « \/ », non-ASCII raw only when it has raw non-ASCII
     * bytes, then with pretty-printing and with « 1.0 » kept.
     *
     * @param mixed $decoded
     */
    private static function mirrorFlags(string $value, $decoded): ?int
    {
        $flags = 0;
        if (\strpos($value, '\/') === false && \strpos($value, '/') !== false) {
            $flags |= \JSON_UNESCAPED_SLASHES;
        }
        if (\preg_match('/[\x80-\xFF]/', $value) === 1) {
            $flags |= \JSON_UNESCAPED_UNICODE;
        }
        $extra = [0];
        if (\strpos($value, "\n") !== false) {
            $extra = [\JSON_PRETTY_PRINT, \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION];
        } elseif (\strpos($value, '.0') !== false) {
            $extra[] = \JSON_PRESERVE_ZERO_FRACTION;
        }
        foreach ($extra as $more) {
            if (\json_encode($decoded, $flags | $more) === $value) {
                return $flags | $more;
            }
        }
        return null;
    }

    /**
     * True when a string of the document (key or value) that may hold a
     * search is itself serialized or JSON: the text route would miss it or
     * break it. Read from the text's string tokens, so a key given twice and
     * a string at any depth are seen.
     */
    private static function holdsNestedText(string $value, Pairs $pairs): bool
    {
        if (\preg_match_all(self::STRING_TOKEN, $value, $m) === false) {
            return true;
        }
        foreach ($m[0] as $token) {
            if (!$pairs->mayMatch($token) && \strpos($token, '\\') === false) {
                continue;
            }
            $node = \json_decode($token, false, 512, \JSON_INVALID_UTF8_SUBSTITUTE);
            // A shortcode such as « [gallery …] » looks like JSON and is not:
            // only a string that decodes counts.
            if (\is_string($node) && $pairs->mayMatch($node)
                && (SerializedValue::looks($node) || (self::looks($node) && \json_decode($node) !== null))) {
                return true;
            }
        }
        return false;
    }

    /** True when a string of the document, decoded, holds a search (not a number, not the raw text). */
    private static function tokenMatches(string $value, Pairs $pairs): bool
    {
        if (!$pairs->mayMatch($value)) {
            return false;
        }
        if (\preg_match_all(self::STRING_TOKEN, $value, $m) === false) {
            return true;
        }
        foreach ($m[0] as $token) {
            $node = \json_decode($token, false, 512, \JSON_INVALID_UTF8_SUBSTITUTE);
            if (\is_string($node) ? $pairs->matches($node) : $pairs->matches($token)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The members of a decoded document: every element of a list and every
     * entry of an object, at every depth (fewer after a rewrite: keys merged).
     *
     * @param mixed $node
     */
    private static function members($node): int
    {
        if (!\is_array($node) && !$node instanceof \stdClass) {
            return 0;
        }
        $n = 0;
        foreach ((array) $node as $v) {
            $n += 1 + self::members($v);
        }
        return $n;
    }
}
