<?php

declare(strict_types=1);

namespace Bivrotha;

/** Identifier helpers (shared vectors: sdk/conformance.d/dx-sdk-helpers.json, run by every SDK). */
final class Identifiers
{
    private const SENSITIVE = ['password', 'passwd', 'secret', 'token', 'ssn', 'cvv', 'cvc', 'cardnumber', 'authorization', 'apikey'];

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

    /**
     * A copy with sensitive keys set to "[redacted]" and email addresses in text to "[email]".
     * @param mixed $value
     * @return mixed
     */
    public static function scrubPii($value)
    {
        if (is_string($value)) {
            return preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $key = str_replace(['_', '-'], '', strtolower((string) $k));
            $hit = false;
            foreach (self::SENSITIVE as $w) {
                if (str_contains($key, $w)) {
                    $hit = true;
                    break;
                }
            }
            $out[$k] = $hit ? '[redacted]' : self::scrubPii($v);
        }
        return $out;
    }
}
