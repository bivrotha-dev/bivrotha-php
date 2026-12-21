<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * Sending signed envelopes to a connector source. `$ingestUrl` is the `ingestUrl` of `POST /integrations`;
 * the body is signed with the source's secret like a webhook (`X-Bivrotha-Signature`).
 */
final class Envelopes
{
    /** The most envelopes one request carries (the edge answers 400 too_many past it). */
    public const MAX_BATCH = 100;

    /**
     * Sends 1 to MAX_BATCH envelopes (arrays shaped like the envelope) in one request, signed with
     * $secret. A batch is not atomic: read the per-item results, one per envelope in request order. A
     * single envelope the consent lane did not keep comes back with `lane` "anonymous". A refused request
     * (401, 400 too_many) throws BivrothaException; an empty or oversized batch is refused without a
     * request. $now is a unix time (default the clock). $post(url, headers, body) returns [status, body]
     * and replaces the network, for tests.
     *
     * @param list<array<string, mixed>> $envelopes
     * @return list<array<string, mixed>>
     */
    public static function sendEnvelopes(string $ingestUrl, string $secret, array $envelopes, ?int $now = null, ?callable $post = null): array
    {
        $envelopes = array_values($envelopes);
        $n = count($envelopes);
        if ($n === 0 || $n > self::MAX_BATCH) {
            throw new BivrothaException(400, json_encode([
                'error' => 'too_many',
                'message' => 'a batch holds 1 to ' . self::MAX_BATCH . " envelopes, got {$n}",
            ], JSON_THROW_ON_ERROR));
        }
        $body = json_encode($n === 1 ? $envelopes[0] : $envelopes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type' => 'application/json', Webhook::SIGNATURE_HEADER => Webhook::sign($secret, $body, $now ?? time())];
        [$status, $raw] = ($post ?? [self::class, 'post'])($ingestUrl, $headers, $body);
        $raw = substr((string) $raw, 0, 1 << 20);
        if ($status < 200 || $status > 299) {
            throw new BivrothaException((int) $status, $raw);
        }
        $answer = json_decode($raw, true);
        $answer = is_array($answer) ? $answer : []; // an unreadable 2xx body is an answer with nothing in it
        if (isset($answer['results']) && is_array($answer['results'])) {
            return $answer['results'];
        }
        $one = ['id' => $envelopes[0]['id'] ?? null, 'status' => 'accepted', 'events' => (int) ($answer['accepted'] ?? 0)];
        $w = $answer['warnings'] ?? null;
        if (is_array($w) && isset($w[0]) && is_array($w[0])) {
            $one['lane'] = 'anonymous';
            $one['reason'] = $w[0]['code'] ?? null;
        }
        return [$one];
    }

    /** @return array{0: int, 1: string} */
    private static function post(string $url, array $headers, string $body): array
    {
        $lines = ['connection: close'];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => $lines, 'content' => $body,
            'timeout' => 30, 'ignore_errors' => true, 'follow_location' => 0, 'protocol_version' => 1.1,
        ]]);
        $fp = @fopen($url, 'rb', false, $ctx);
        if ($fp === false) {
            throw new BivrothaException(0, json_encode(['error' => 'network', 'message' => error_get_last()['message'] ?? 'request failed'], JSON_THROW_ON_ERROR));
        }
        $res = stream_get_meta_data($fp)['wrapper_data'] ?? [];
        $raw = (string) stream_get_contents($fp);
        fclose($fp);
        if (!preg_match('#^HTTP/\S+ (\d{3})#', (string) ($res[0] ?? ''), $m)) {
            throw new BivrothaException(0, json_encode(['error' => 'network', 'message' => 'malformed response'], JSON_THROW_ON_ERROR));
        }
        return [(int) $m[1], $raw];
    }
}
