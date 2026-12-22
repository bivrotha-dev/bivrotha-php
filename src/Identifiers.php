<?php

declare(strict_types=1);

namespace Bivrotha;

/** Identifier helpers (shared vectors: sdk/conformance.d/dx-sdk-helpers.json, run by every SDK). */
final class Identifiers
{
    // A key is secret by its whole segments (camelCase, _, -, .), never by a substring: max_tokens, token_count,
    // tokenizer and passwordless_enabled are not.
    private const WORDS = ['password', 'passwd', 'pwd', 'passphrase', 'secret', 'ssn', 'cvv', 'cvc', 'authorization'];
    private const JOINED = ['apikey', 'accesskey', 'privatekey', 'secretkey', 'cardnumber', 'cardnum', 'accesstoken', 'refreshtoken', 'idtoken', 'authtoken', 'apitoken', 'bearertoken', 'sessiontoken', 'csrftoken'];

    /** Trimmed, lower-cased address; for gmail.com and googlemail.com also without dots and +tag. null when it is not an address. */
    public static function normalizeEmail(string $raw): ?string
    {
        $s = strtolower(trim($raw));
        $at = strpos($s, '@');
        if ($at === false || $at < 1 || $at !== strrpos($s, '@') || preg_match('/\s/', $s)) {
            return null;
        }
        $local = substr($s, 0, $at);
        $domain = substr($s, $at + 1);
        if (!str_contains($domain, '.') || str_starts_with($domain, '.') || str_ends_with($domain, '.')) {
            return null;
        }
        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $local = str_replace('.', '', explode('+', $local)[0]);
            $domain = 'gmail.com';
            if ($local === '') {
                return null;
            }
        }
        return "{$local}@{$domain}";
    }

    /** E.164 (+14155552671) or null. A number without + or 00 needs $defaultCallingCode (digits, e.g. "44"); its one leading 0 is dropped, except for code 1. */
    public static function normalizePhone(string $raw, ?string $defaultCallingCode = null): ?string
    {
        $s = trim($raw);
        if (!preg_match('/^\+?[\d\s().-]*$/', $s)) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $s);
        if (str_starts_with($s, '+')) {
            // the digits are the full number
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif ($defaultCallingCode !== null && preg_match('/^\d{1,3}$/', $defaultCallingCode)) {
            $digits = $defaultCallingCode . ($defaultCallingCode === '1' ? $digits : preg_replace('/^0/', '', $digits));
        } else {
            return null;
        }
        return preg_match('/^[1-9]\d{7,14}$/', $digits) ? "+{$digits}" : null;
    }

    /** SHA-256 (lower-case hex) of the normalized email or phone, the form ad platforms match on; null when it does not normalize. */
    public static function hashIdentifier(string $kind, string $raw, ?string $defaultCallingCode = null): ?string
    {
        if ($kind !== 'email' && $kind !== 'phone') {
            throw new \InvalidArgumentException('kind is email or phone');
        }
        $v = $kind === 'email' ? self::normalizeEmail($raw) : self::normalizePhone($raw, $defaultCallingCode);
        return $v === null ? null : hash('sha256', $v);
    }

    private static function secretKey(string $key): bool
    {
        $seg = array_map('strtolower', preg_split('/[^A-Za-z0-9]+/', preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $key), -1, PREG_SPLIT_NO_EMPTY));
        if ($seg === ['token']) {
            return true;
        }
        foreach ($seg as $i => $w) {
            if (in_array($w, self::WORDS, true) || in_array($w, self::JOINED, true) || ($i > 0 && in_array($seg[$i - 1] . $w, self::JOINED, true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * A copy with secret keys set to "[redacted]" and email addresses in text to "[email]". $allow and $deny are key
     * names (any case, exact) that are never or always redacted; deny wins.
     * @param mixed $value
     * @param list<string> $allow
     * @param list<string> $deny
     * @return mixed
     */
    public static function scrubPii($value, array $allow = [], array $deny = [])
    {
        if (is_string($value)) {
            return preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $a = array_map('strtolower', $allow);
        $d = array_map('strtolower', $deny);
        $out = [];
        foreach ($value as $k => $v) {
            $l = strtolower((string) $k);
            $out[$k] = in_array($l, $d, true) || (!in_array($l, $a, true) && self::secretKey((string) $k))
                ? '[redacted]'
                : self::scrubPii($v, $allow, $deny);
        }
        return $out;
    }
}
