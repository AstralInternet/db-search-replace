<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * A JSON document (Gutenberg and Elementor data, plugin settings, json
 * columns).
 *
 * Decoding and encoding a document again changes more than the text asked
 * for: {} may become [], a big integer becomes 1.2e+19, spacing and escapes
 * change. So literal pairs are applied to the document as TEXT whenever that
 * is safe (Pairs::jsonTextSafe(): a match can only fall inside a string or a
 * key), raw and JSON-escaped, and every other byte stays.
 *
 * Decoding is kept for what text cannot do: a string of the document that is
 * itself serialized (its lengths) or JSON (escaped twice), pairs a match of
 * which could fall outside a string (« 1 » → « 2 » would change numbers), and
 * regular expressions. The document is then rewritten through
 * ValueReplacer::walk() only when this PHP writes it back byte for byte
 * (compact or pretty-printed, slashes and Unicode escaped or not); otherwise
 * it is left as it is, reported as « json-unsafe ».
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class JsonValue
{
    /** True when $value looks like a JSON object or list (it may still not decode). */
    public static function looks(string $value): bool
    {
        $data = \trim($value);
        if (\strlen($data) < 2) {
            return false;
        }
        $first = $data[0];
        $last  = $data[\strlen($data) - 1];
        return ($first === '{' && $last === '}') || ($first === '[' && $last === ']');
    }

    /**
     * Rewrite a $value that looks() like JSON. One that does not decode (a
     * shortcode, « [gallery ids=…] ») is plain text.
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function replace(string $value, Pairs $pairs, int $depth): array
    {
        $decoded = \json_decode($value);
        if ($decoded === null && \json_last_error() !== \JSON_ERROR_NONE) {
            return ValueReplacer::plain($value, $pairs);
        }

        if ($pairs->jsonTextSafe() && !self::holdsNested($decoded, $pairs, 0)) {
            $new = $pairs->applyJsonText($value);
            if ($new === $value) {
                return ValueReplacer::same($value, 'json');
            }
            // Cannot happen by construction; checked all the same before a write.
            if (\json_decode($new) === null && \json_last_error() !== \JSON_ERROR_NONE) {
                return ValueReplacer::same($value, 'json-unsafe', true);
            }
            return ['value' => $new, 'modified' => true, 'shape' => 'json', 'unsafe' => false];
        }

        $flags = self::mirrorFlags($value, $decoded);
        if ($flags === null) {
            return ValueReplacer::same($value, 'json-unsafe', $pairs->matches($value));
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
     * True when a string of the decoded document that may hold a search is
     * itself serialized or JSON: the text route would miss it or break it.
     *
     * @param mixed $node
     */
    private static function holdsNested($node, Pairs $pairs, int $depth): bool
    {
        if ($depth > ValueReplacer::MAX_DEPTH) {
            return false;
        }
        if (\is_string($node)) {
            // A shortcode such as « [gallery …] » looks like JSON and is not:
            // only a string that decodes counts.
            return $pairs->mayMatch($node)
                && (SerializedValue::looks($node) || (self::looks($node) && \json_decode($node) !== null));
        }
        if (\is_array($node) || $node instanceof \stdClass) {
            foreach ((array) $node as $v) {
                if (self::holdsNested($v, $pairs, $depth + 1)) {
                    return true;
                }
            }
        }
        return false;
    }
}
