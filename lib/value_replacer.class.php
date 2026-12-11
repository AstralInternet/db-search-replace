<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * Rewrite the text inside one value without breaking what holds it.
 *
 * A value is one of three shapes, each with its own rewrite:
 *   serialized   PHP serialize() output: read as text, its strings rewritten,
 *                their lengths counted again (SerializedValue);
 *   json         a JSON document: rewritten as text when that is safe, which
 *                keeps every other byte of it (JsonValue);
 *   plain        anything else: the pairs, raw and JSON-escaped (Pairs).
 * A string inside a serialized or JSON value may itself be serialized or
 * JSON: it is rewritten the same way, to MAX_DEPTH.
 *
 * What cannot be rewritten safely is LEFT AS IT IS and flagged `unsafe`,
 * never rewritten as plain text: a plain rewrite of serialized bytes changes
 * a string without its length, and PHP can no longer read the value. The
 * shapes left: serialized-unreadable, json-unsafe, key-collision (a rewrite
 * would merge two keys), regex-error. `unsafe` is only set when the part
 * left holds a search: the run then says which rows.
 *
 * replaceIn() is replace() for a column read as its own bytes: a latin1
 * column that an application filled through a UTF-8 connection holds
 * serialized lengths counted in UTF-8, so such a value is read again as the
 * application sees it (cp1252 made UTF-8), rewritten, and stored back.
 *
 * Every function is pure: no state, nothing written.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class ValueReplacer
{
    /** How deep values nested in strings are followed; deeper parts stay as they are. */
    public const MAX_DEPTH = 32;

    /**
     * Apply $pairs to $value.
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function replace(string $value, Pairs $pairs): array
    {
        if ($value === '' || $pairs->isEmpty() || !$pairs->mayMatch($value)) {
            return self::same($value, 'plain');
        }
        return self::replaceAt($value, $pairs, 0);
    }

    /**
     * Apply $pairs to a value of a column read as bytes in $charset ('' for
     * a UTF-8 column). In a latin1 column, a value that does not read as it
     * is (its serialized lengths, or its JSON, counted in UTF-8: the
     * application wrote it through a UTF-8 connection) is read as UTF-8 —
     * MySQL's latin1 is cp1252 — and written back in latin1, its lengths
     * counted in UTF-8 as the application counts them.
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function replaceIn(string $value, Pairs $pairs, string $charset): array
    {
        $r = self::replace($value, $pairs);
        if ($charset !== 'latin1' || !$r['unsafe'] || $r['modified']
            || !\in_array($r['shape'], ['serialized-unreadable', 'json-unsafe'], true)
            || \preg_match('/[\x80-\xFF]/', $value) !== 1) {
            return $r;
        }
        $view = Database::cp1252ToUtf8($value);
        $v    = self::replace($view, $pairs);
        if ($v['unsafe'] && !$v['modified']) {
            return $r;
        }
        if (!$v['modified']) {
            return self::same($value, $v['shape'], $v['unsafe']);
        }
        $back = Database::utf8ToCp1252($v['value']);
        return $back === null ? $r : ['value' => $back, 'modified' => true, 'shape' => $v['shape'], 'unsafe' => $v['unsafe']];
    }

    /**
     * Apply $pairs to a value at $depth of a walk: picks the shape and hands
     * it on.
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function replaceAt(string $value, Pairs $pairs, int $depth): array
    {
        if (SerializedValue::looks($value)) {
            return SerializedValue::replace($value, $pairs, $depth);
        }
        if (JsonValue::looks($value)) {
            return JsonValue::replace($value, $pairs, $depth);
        }
        return self::plain($value, $pairs);
    }

    /**
     * Apply $pairs to $value as plain text.
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function plain(string $value, Pairs $pairs): array
    {
        $new = $pairs->apply($value);
        if ($new === null) {
            return self::same($value, 'regex-error', true);
        }
        return ['value' => $new, 'modified' => $new !== $value, 'shape' => 'plain', 'unsafe' => false];
    }

    /**
     * Walk a decoded JSON value (arrays and stdClass objects) and rewrite its
     * strings; keys are kept, as a program may look them up.
     *
     * @param mixed $node
     * @param bool  $modified set to true when a string changed
     * @param bool  $unsafe   set to true when a part holding a search was left
     * @return mixed
     */
    public static function walk($node, Pairs $pairs, int $depth, bool &$modified, bool &$unsafe)
    {
        if (\is_string($node)) {
            if ($node === '' || !$pairs->mayMatch($node)) {
                return $node;
            }
            if ($depth >= self::MAX_DEPTH) {
                $unsafe = $unsafe || $pairs->matches($node);
                return $node;
            }
            $r        = self::replaceAt($node, $pairs, $depth + 1);
            $unsafe   = $unsafe || $r['unsafe'];
            $modified = $modified || $r['modified'];
            return $r['value'];
        }
        if ((\is_array($node) || $node instanceof \stdClass) && $depth > 8 * self::MAX_DEPTH) {
            $unsafe = true;
            return $node;
        }
        if (\is_array($node)) {
            $out = [];
            foreach ($node as $k => $v) {
                $out[$k] = self::walk($v, $pairs, $depth + 1, $modified, $unsafe);
            }
            return $out;
        }
        if ($node instanceof \stdClass) {
            foreach (\get_object_vars($node) as $k => $v) {
                $node->{$k} = self::walk($v, $pairs, $depth + 1, $modified, $unsafe);
            }
            return $node;
        }
        return $node;
    }

    /**
     * The answer for a value left as it is.
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function same(string $value, string $shape, bool $unsafe = false): array
    {
        return ['value' => $value, 'modified' => false, 'shape' => $shape, 'unsafe' => $unsafe];
    }
}
