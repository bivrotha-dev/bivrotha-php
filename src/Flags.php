<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * Flags ruleset v2 evaluation, mirroring engine/crates/experiment and sdk/py/bivrotha/flags.py.
 * Pure: no I/O. sdk/flags-v2-vectors.json pins every SDK to the same answers. Flags are the
 * decoded (associative-array) entries of the /v1/flags document.
 */
final class Flags
{
    /** FNV-1a 64 over salt, flag and subject (each followed by 0xff); top 53 bits as [0, 1). */
    public static function bucket(string $salt, string $flag, string $subject): float
    {
        // 64-bit unsigned arithmetic in two 32-bit halves (PHP ints are signed and overflow to float).
        [$hi, $lo] = [0xcbf29ce4, 0x84222325];
        foreach ([$salt, $flag, $subject] as $part) {
            foreach (array_merge(array_values(unpack('C*', $part) ?: []), [0xff]) as $b) {
                $lo ^= $b;
                // h * 0x100000001b3 = h * 0x1b3 + (h << 40)
                $l = $lo * 0x1b3;
                $hi = ($hi * 0x1b3 + ($l >> 32) + ($lo << 8)) & 0xffffffff;
                $lo = $l & 0xffffffff;
            }
        }
        return ($hi * 2097152 + ($lo >> 11)) / 9007199254740992;
    }

    private static function num(mixed $v): bool
    {
        return is_int($v) || is_float($v);
    }

    /** JSON equality: numbers by value, never a bool against a number. */
    private static function same(mixed $a, mixed $b): bool
    {
        if (self::num($a) && self::num($b)) {
            return (float) $a === (float) $b;
        }
        if (self::num($a) || self::num($b) || is_bool($a) !== is_bool($b)) {
            return false;
        }
        return $a === $b;
    }

    /** RFC 3339 to Unix ms; null when malformed (the bound is then ignored, like the engine). */
    public static function parseRfc3339Ms(?string $s): ?int
    {
        $re = '/^(\d{4})-(\d{2})-(\d{2})[Tt ](\d{2}):(\d{2}):(\d{2})(\.\d+)?(Z|z|[+-]\d{2}:\d{2})$/';
        if ($s === null || !preg_match($re, $s, $m)) {
            return null;
        }
        [$y, $mo, $d, $h, $mi, $se] = array_map('intval', array_slice($m, 1, 6));
        if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $se > 60) {
            return null;
        }
        $tz = strtoupper($m[8]) === 'Z' ? '+00:00' : $m[8];
        $t = new \DateTimeImmutable(sprintf('%04d-%02d-%02dT%02d:%02d:%02d%s', $y, $mo, $d, $h, $mi, $se, $tz));
        $frac = (int) str_pad(substr(($m[7] ?? '') === '' ? '.' : $m[7], 1, 3), 3, '0');
        return $t->getTimestamp() * 1000 + $frac;
    }

    /** One targeting condition; a missing attribute only satisfies the negative operators. */
    public static function matches(array $c, array $ctx): bool
    {
        $attr = (string) ($c['attr'] ?? '');
        $op = (string) ($c['op'] ?? '');
        $want = $c['value'] ?? null;
        $actual = match (true) {
            $attr === 'audience' => array_values($ctx['segments'] ?? []),
            $attr === 'environment' => $ctx['environment'] ?? null,
            $attr === 'subject' => $ctx['subject'] ?? '',
            str_starts_with($attr, 'trait.') => ($ctx['traits'] ?? [])[substr($attr, 6)] ?? null,
            default => null,
        };
        $missing = $actual === null;
        if ($op === 'exists' || $op === 'known') {
            return !$missing;
        }
        if ($op === 'not_exists' || $op === 'unknown') {
            return $missing;
        }
        $wants = is_array($want) && array_is_list($want) ? $want : [$want];
        $anyIn = static function (mixed $a) use ($wants): bool {
            foreach (is_array($a) && array_is_list($a) ? $a : [$a] as $x) {
                foreach ($wants as $w) {
                    if (self::same($x, $w)) {
                        return true;
                    }
                }
            }
            return false;
        };
        if ($op === 'not_in' || $op === 'neq') {
            return $missing || !$anyIn($actual);
        }
        if ($missing) {
            return false;
        }
        switch ($op) {
            case 'in':
            case 'eq':
                return $anyIn($actual);
            case 'gt':
            case 'gte':
            case 'lt':
            case 'lte':
                if (!((self::num($actual) && self::num($want)) || (is_string($actual) && is_string($want)))) {
                    return false;
                }
                $o = $actual <=> $want;
                return ['gt' => $o > 0, 'gte' => $o >= 0, 'lt' => $o < 0, 'lte' => $o <= 0][$op];
            case 'contains':
                if (is_string($actual)) {
                    return is_string($want) && str_contains($actual, $want);
                }
                if (is_array($actual)) {
                    foreach ($actual as $x) {
                        if (self::same($x, $want)) {
                            return true;
                        }
                    }
                }
                return false;
        }
        return false;
    }

    /**
     * ctx: subject, personalization, segments, traits, environment, now (Unix ms; absent = no
     * schedule). Returns ['variant', 'value', 'exposure']; exposure only for a random assignment.
     */
    public static function evaluate(array $flag, array $ctx): array
    {
        $variants = $flag['variants'] ?? [];
        $decide = static function (string $key, bool $exposure) use ($variants): array {
            $v = null;
            foreach ($variants as $x) {
                if (($x['key'] ?? null) === $key) {
                    $v = $x['value'] ?? null;
                    break;
                }
            }
            return ['variant' => $key, 'value' => $v ?? $key, 'exposure' => $exposure];
        };
        $default = $decide((string) ($flag['default_variant'] ?? 'control'), false);
        $total = 0;
        foreach ($variants as $v) {
            $total += $v['weight'] ?? 0;
        }
        $subject = (string) ($ctx['subject'] ?? '');
        if (empty($ctx['personalization']) || empty($flag['enabled']) || $total == 0 || $subject === '') {
            return $default;
        }
        $envs = $flag['environments'] ?? [];
        if ($envs && !in_array($ctx['environment'] ?? null, $envs, true)) {
            return $default;
        }
        if (isset($ctx['now'])) {
            $start = self::parseRfc3339Ms($flag['start_at'] ?? null);
            $end = self::parseRfc3339Ms($flag['end_at'] ?? null);
            if (($start !== null && $ctx['now'] < $start) || ($end !== null && $ctx['now'] >= $end)) {
                return $default;
            }
        }
        $key = (string) ($flag['key'] ?? '');
        $split = static function (float $pct) use ($key, $subject, $total, $variants, $decide, $default): array {
            if (self::bucket('rollout', $key, $subject) * 100 >= min(100.0, max(0.0, $pct))) {
                return $default;
            }
            $at = self::bucket('variant', $key, $subject) * $total;
            foreach ($variants as $v) {
                $w = $v['weight'] ?? 0;
                if ($at < $w) {
                    return $decide($v['key'], true);
                }
                $at -= $w;
            }
            return $default;
        };
        foreach ($flag['rules'] ?? [] as $r) {
            $all = true;
            foreach ($r['conditions'] ?? [] as $c) {
                if (!self::matches($c, $ctx)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                if (isset($r['variant'])) {
                    return $decide((string) $r['variant'], false);
                }
                return $split((float) ($r['rollout_pct'] ?? 100.0));
            }
        }
        $aud = $flag['audience'] ?? '';
        if ($aud !== '' && $aud !== null && !in_array($aud, $ctx['segments'] ?? [], true)) {
            return $default;
        }
        return $split((float) ($flag['rollout_pct'] ?? 100.0));
    }
}
