<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 *
 * A PHP-serialized value (WordPress options, post meta, widget and theme
 * settings). The s:N: prefix of a string counts its bytes: a plain rewrite
 * that changes a string's length leaves a value PHP can no longer read.
 *
 * The value is never given to unserialize() to be rewritten. It is READ AS
 * TEXT, token by token, and written again with each string value rewritten
 * and its length counted afresh; every other byte is copied as it was. So:
 *   - an object (O:) is rewritten like an array, its class never loaded,
 *     its code never run (no __wakeup, no __destruct, no autoloader);
 *   - floats, references (r:, R:) and enums (E:) are kept byte for byte;
 *   - the keys of arrays and objects are kept too, as a program looks them
 *     up: a key holding a search is reported (shape « serialized-key »),
 *     unless Pairs::rewritesKeys() asks to rewrite keys as well;
 *   - a string holding another serialized or JSON value is rewritten the
 *     same way, through ValueReplacer, to ValueReplacer::MAX_DEPTH.
 * A C: value (a class with its own Serializable format) is opaque: copied as
 * it is, and flagged when it holds a search.
 *
 * looks() is strict, as WordPress's is_serialized() is: a text that merely
 * starts with « a: » or « s: » is plain text, not a serialized value that
 * failed to read. A value that passes it and still does not read (cut short,
 * or counted in another character set) is left as it is, never rewritten as
 * plain text: it is reported as « serialized-unreadable ».
 *
 * A rewritten value is checked before it is returned: unserialize() with
 * allowed_classes false (no class is loaded) must read it, as it read the
 * original. Leading and trailing white space is kept.
 */

namespace Astral360\SearchReplace;

\defined('ASTRAL360_SRDB') || exit;

final class SerializedValue
{
    /** The deepest nesting of arrays and objects read; a deeper value is left as it is. */
    private const MAX_NESTING = 512;

    private string $s;
    private int $n;
    private int $pos = 0;
    private string $out = '';
    private Pairs $pairs;
    private int $depth;
    private bool $modified = false;
    private bool $unsafe = false;

    /** True once a C: or an E: was met: PHP may not read those without their class. */
    private bool $opaque = false;

    /** True once a key holding a search was kept as it was. */
    private bool $keyKept = false;

    private function __construct(string $s, Pairs $pairs, int $depth)
    {
        $this->s     = $s;
        $this->n     = \strlen($s);
        $this->pairs = $pairs;
        $this->depth = $depth;
    }

    /** True when $value is a serialized value by WordPress's strict rules. */
    public static function looks(string $value): bool
    {
        $data = \trim($value);
        if ($data === 'N;') {
            return true;
        }
        if (\strlen($data) < 4 || $data[1] !== ':') {
            return false;
        }
        $last = \substr($data, -1);
        if ($last !== ';' && $last !== '}') {
            return false;
        }
        switch ($data[0]) {
            case 's':
                return \substr($data, -2, 1) === '"' && \preg_match('/^s:[0-9]+:"/', $data) === 1;
            case 'a':
            case 'O':
            case 'C':
            case 'E':
                return \preg_match('/^' . $data[0] . ':[0-9]+:/', $data) === 1;
            case 'b':
            case 'i':
            case 'd':
                return \preg_match('/^' . $data[0] . ':[0-9.E+-]+;$/', $data) === 1;
        }
        return false;
    }

    /**
     * Rewrite the strings of a serialized $value (one that looks()).
     *
     * @return array{value: string, modified: bool, shape: string, unsafe: bool}
     */
    public static function replace(string $value, Pairs $pairs, int $depth): array
    {
        $core = \trim($value);
        // A number, a boolean or null holds no text.
        if ($core === 'N;' || \in_array($core[0], ['b', 'i', 'd'], true)) {
            return ValueReplacer::same($value, 'serialized');
        }

        $p = new self($core, $pairs, $depth);
        if (!$p->value(0) || $p->pos !== $p->n) {
            return ValueReplacer::same($value, 'serialized-unreadable', $pairs->matches($value));
        }
        $shape = $p->keyKept ? 'serialized-key' : 'serialized';
        if (!$p->modified) {
            return ValueReplacer::same($value, $shape, $p->unsafe || $p->keyKept);
        }
        // The safety net: what PHP read before, it must read after.
        if (!self::readsBack($p->out) && (self::readsBack($core) || !$p->opaque)) {
            return ValueReplacer::same($value, 'serialized-unreadable', true);
        }

        $lead = (string) \substr($value, 0, \strlen($value) - \strlen(\ltrim($value)));
        $tail = (string) \substr($value, \strlen(\rtrim($value)));
        return ['value' => $lead . $p->out . $tail, 'modified' => true, 'shape' => $shape, 'unsafe' => $p->unsafe || $p->keyKept];
    }

    /**
     * True when unserialize() reads $s without loading any class (objects
     * become __PHP_Incomplete_Class: nothing of theirs runs).
     */
    public static function readsBack(string $s): bool
    {
        if (\trim($s) === 'b:0;') {
            return true;
        }
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            $v = \unserialize($s, ['allowed_classes' => false]);
        } catch (\Throwable $e) {
            return false;
        } finally {
            \restore_error_handler();
        }
        return $v !== false;
    }

    /** Read one value at $pos and write it to $out. False when the text is not serialized. */
    private function value(int $level): bool
    {
        if ($this->pos >= $this->n) {
            return false;
        }
        switch ($this->s[$this->pos]) {
            case 'N':
                return $this->copy('/\GN;/');
            case 'b':
                return $this->copy('/\Gb:[01];/');
            case 'i':
                return $this->copy('/\Gi:[+-]?[0-9]+;/');
            case 'd':
                return $this->copy('/\Gd:(?:-?INF|NAN|[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?);/');
            case 'r':
            case 'R':
                return $this->copy('/\G[rR]:[0-9]+;/');
            case 's':
                return $this->string(true);
            case 'a':
                return $this->container($level, false);
            case 'O':
                return $this->container($level, true);
            case 'C':
                return $this->custom();
            case 'E':
                return $this->enum();
        }
        return false;
    }

    /** Copy the token $regex matches at $pos. */
    private function copy(string $regex): bool
    {
        if (\preg_match($regex, $this->s, $m, 0, $this->pos) !== 1) {
            return false;
        }
        $this->out .= $m[0];
        $this->pos += \strlen($m[0]);
        return true;
    }

    /**
     * Read s:N:"…"; at $pos: rewritten with its length counted again (a
     * value, or a key when keys are rewritten), or copied as it is (a key).
     */
    private function string(bool $rewrite): bool
    {
        if (\preg_match('/\Gs:([0-9]+):"/', $this->s, $m, 0, $this->pos) !== 1) {
            return false;
        }
        $len   = (int) $m[1];
        $start = $this->pos + \strlen($m[0]);
        if ($start + $len + 2 > $this->n || \substr($this->s, $start + $len, 2) !== '";') {
            return false;
        }
        $token     = (string) \substr($this->s, $this->pos, $start + $len + 2 - $this->pos);
        $this->pos = $start + $len + 2;
        if ($len === 0) {
            $this->out .= $token;
            return true;
        }
        $content = (string) \substr($this->s, $start, $len);
        if (!$rewrite) {
            if (!$this->keyKept && $this->pairs->mayMatch($content) && $this->pairs->matches($content)) {
                $this->keyKept = true;
            }
            $this->out .= $token;
            return true;
        }

        if (!$this->pairs->mayMatch($content)) {
            $this->out .= $token;
            return true;
        }
        if ($this->depth >= ValueReplacer::MAX_DEPTH) {
            $this->unsafe = $this->unsafe || $this->pairs->matches($content);
            $this->out   .= $token;
            return true;
        }
        $r = ValueReplacer::replaceAt($content, $this->pairs, $this->depth + 1);
        $this->unsafe = $this->unsafe || $r['unsafe'];
        if (!$r['modified']) {
            $this->out .= $token;
            return true;
        }
        $this->modified = true;
        $this->out     .= 's:' . \strlen($r['value']) . ':"' . $r['value'] . '";';
        return true;
    }

    /** An array (a:N:{…}) or an object (O:L:"Class":N:{…}): keys kept, values read in turn. */
    private function container(int $level, bool $object): bool
    {
        if ($level >= self::MAX_NESTING) {
            return false;
        }
        if ($object) {
            if (\preg_match('/\GO:([0-9]+):"/', $this->s, $m, 0, $this->pos) !== 1) {
                return false;
            }
            $after = $this->pos + \strlen($m[0]) + (int) $m[1];
            if ($after + 2 > $this->n || \substr($this->s, $after, 2) !== '":'
                || \preg_match('/\G([0-9]+):\{/', $this->s, $c, 0, $after + 2) !== 1) {
                return false;
            }
            $end = $after + 2 + \strlen($c[0]);
        } else {
            if (\preg_match('/\Ga:([0-9]+):\{/', $this->s, $c, 0, $this->pos) !== 1) {
                return false;
            }
            $end = $this->pos + \strlen($c[0]);
        }
        $this->out .= (string) \substr($this->s, $this->pos, $end - $this->pos);
        $this->pos  = $end;

        $count = (int) $c[1];
        for ($i = 0; $i < $count; $i++) {
            if (!$this->key() || !$this->value($level + 1)) {
                return false;
            }
        }
        if ($this->pos >= $this->n || $this->s[$this->pos] !== '}') {
            return false;
        }
        $this->out .= '}';
        $this->pos++;
        return true;
    }

    /** A key of an array or an object: an int or a string, kept as it is. */
    private function key(): bool
    {
        if ($this->pos >= $this->n) {
            return false;
        }
        if ($this->s[$this->pos] === 'i') {
            return $this->copy('/\Gi:[+-]?[0-9]+;/');
        }
        return $this->s[$this->pos] === 's' && $this->string($this->pairs->rewritesKeys());
    }

    /** C:L:"Class":N:{payload}: a format of the class's own, copied as it is. */
    private function custom(): bool
    {
        if (\preg_match('/\GC:([0-9]+):"/', $this->s, $m, 0, $this->pos) !== 1) {
            return false;
        }
        $after = $this->pos + \strlen($m[0]) + (int) $m[1];
        if ($after + 2 > $this->n || \substr($this->s, $after, 2) !== '":'
            || \preg_match('/\G([0-9]+):\{/', $this->s, $c, 0, $after + 2) !== 1) {
            return false;
        }
        $start = $after + 2 + \strlen($c[0]);
        $len   = (int) $c[1];
        if ($start + $len + 1 > $this->n || $this->s[$start + $len] !== '}') {
            return false;
        }
        $payload = (string) \substr($this->s, $start, $len);
        if ($this->pairs->matches($payload)) {
            $this->unsafe = true;
        }
        $this->opaque = true;
        $this->out   .= (string) \substr($this->s, $this->pos, $start + $len + 1 - $this->pos);
        $this->pos    = $start + $len + 1;
        return true;
    }

    /** E:L:"Class:Case"; (PHP 8.1 enums): copied as it is. */
    private function enum(): bool
    {
        if (\preg_match('/\GE:([0-9]+):"/', $this->s, $m, 0, $this->pos) !== 1) {
            return false;
        }
        $end = $this->pos + \strlen($m[0]) + (int) $m[1];
        if ($end + 2 > $this->n || \substr($this->s, $end, 2) !== '";') {
            return false;
        }
        $this->opaque = true;
        $this->out   .= (string) \substr($this->s, $this->pos, $end + 2 - $this->pos);
        $this->pos    = $end + 2;
        return true;
    }
}
