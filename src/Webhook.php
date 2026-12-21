<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * Webhook signatures. Every Bivrotha webhook, and every signed envelope, carries
 * `X-Bivrotha-Signature: t=<unix>,v1=<hex hmac-sha256 of "<t>.<body>">`. Verify against the raw body,
 * before any JSON parsing.
 */
final class Webhook
{
    public const SIGNATURE_HEADER = 'X-Bivrotha-Signature';
    public const EVENT_HEADER = 'X-Bivrotha-Event';
    public const DELIVERY_HEADER = 'X-Bivrotha-Delivery';
    /** The largest clock difference verify() accepts, in seconds. */
    public const DEFAULT_TOLERANCE = 300;

    /** The signature header value for $body at unix time $t. */
    public static function sign(string $secret, string $body, int $t): string
    {
        return "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", $secret);
    }

    /**
     * True when $header signs $body and its timestamp is within $tolerance seconds of $now (default the
     * clock; a tolerance of 0 or less is DEFAULT_TOLERANCE). Any v1 may match: while a secret is rotated
     * the header carries one v1 per secret.
     */
    public static function verify(string $secret, string $body, ?string $header, int $tolerance = self::DEFAULT_TOLERANCE, ?int $now = null): bool
    {
        $tolerance = $tolerance > 0 ? $tolerance : self::DEFAULT_TOLERANCE;
        $ts = null;
        $v1s = [];
        foreach (explode(',', (string) $header) as $p) {
            $kv = explode('=', trim($p), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't') {
                $ts = $kv[1];
            } elseif ($kv[0] === 'v1' && $kv[1] !== '') {
                $v1s[] = $kv[1];
            }
        }
        if ($ts === null || preg_match('/^-?\d+$/', $ts) !== 1 || $v1s === []) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $ts) > $tolerance) {
            return false;
        }
        $want = hash_hmac('sha256', "{$ts}.{$body}", $secret);
        $ok = false;
        foreach ($v1s as $v) {
            $ok = hash_equals($want, $v) || $ok;
        }
        return $ok;
    }
}
