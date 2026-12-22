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

    /** A BivrothaException the way the edge would answer: status and an `{error, message}` body. */
    private static function refusal(int $status, string $code, string $message): BivrothaException
    {
        return new BivrothaException($status, json_encode(['error' => $code, 'message' => $message], JSON_THROW_ON_ERROR));
    }

    /** The first non-empty value of header $name (any case), or null. */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $k => $v) {
            $v = is_array($v) ? ($v[0] ?? null) : $v;
            if (strcasecmp((string) $k, $name) === 0 && is_string($v) && $v !== '') {
                return $v;
            }
        }
        return null;
    }

    /** The type of a body that carries no X-Bivrotha-Event (journey sends, or a bare signature). */
    private static function typeOf(mixed $data): ?string
    {
        if (!is_array($data)) {
            return null;
        }
        if (is_string($data['type'] ?? null)) {
            return $data['type'];
        }
        if (($data['source'] ?? null) === 'bivrotha' && in_array($data['status'] ?? null, ['firing', 'resolved'], true)) {
            return 'alert.' . $data['status'];
        }
        if (($data['name'] ?? null) === 'journey.send') {
            return is_array($data['attributes'] ?? null) && array_key_exists('reason', $data['attributes']) ? 'journey.message_failed' : 'journey.message_sent';
        }
        return is_string($data['kind'] ?? null) && array_key_exists('change_id', $data) ? $data['kind'] : null;
    }

    /**
     * Verifies a webhook against its raw $body and returns `['type', 'family', 'deliveryId', 'data']`.
     * Pass the request $headers, or $signature alone with $event naming the type. Throws
     * BivrothaException with code `webhook_signature_invalid` (401: bad or missing signature, or a
     * timestamp outside the tolerance) or `webhook_payload_invalid` (400: the body is not JSON). The
     * legacy `sha256=<hmac of body>` of status subscriptions is accepted. A type this SDK version does
     * not know comes back with a null family, so a type added later never breaks a receiver; with
     * $strict it throws `webhook_unknown_type` instead.
     *
     * @param array<string, string|list<string>> $headers
     * @return array{type: string, family: ?string, deliveryId: ?string, data: mixed}
     */
    public static function constructEvent(string $secret, string $body, array $headers = [], ?string $signature = null, ?string $event = null, ?string $deliveryId = null, bool $strict = false, int $tolerance = self::DEFAULT_TOLERANCE, ?int $now = null): array
    {
        $sig = $signature ?? self::header($headers, self::SIGNATURE_HEADER);
        $ok = $sig !== null && str_starts_with($sig, 'sha256=')
            ? hash_equals(hash_hmac('sha256', $body, $secret), substr($sig, 7))
            : self::verify($secret, $body, $sig, $tolerance, $now);
        if (!$ok) {
            throw self::refusal(401, 'webhook_signature_invalid', 'webhook signature does not match the body, or its timestamp is outside the tolerance');
        }
        $data = json_decode($body, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw self::refusal(400, 'webhook_payload_invalid', 'webhook body is not JSON');
        }
        $named = self::header($headers, self::EVENT_HEADER) ?? $event ?? self::typeOf($data);
        if ($named === null) {
            throw self::refusal(400, 'webhook_unknown_type', 'the webhook names no event type');
        }
        $kind = WebhookTypes::SUCCESSORS[$named] ?? $named;
        $family = WebhookTypes::TYPES[$kind] ?? null;
        if ($family === null && $strict) {
            throw self::refusal(400, 'webhook_unknown_type', "unknown webhook event type {$kind}");
        }
        $delivery = self::header($headers, self::DELIVERY_HEADER) ?? $deliveryId;
        if ($delivery === null && $family === 'management' && is_array($data) && is_string($data['id'] ?? null)) {
            $delivery = $data['id'];
        }
        return ['type' => $kind, 'family' => $family, 'deliveryId' => $delivery, 'data' => $data];
    }
}
