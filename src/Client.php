<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * Bivrotha server SDK (no runtime deps). Mirrors sdk/go: same routes, retries and envelope.
 *
 * Consent is fail-closed: nothing is sent until setConsent() is called, and only
 * events whose purpose is granted leave the process.
 */
final class Client
{
    public const VERSION = '0.1.0';
    public const DEFAULT_PURPOSE = 'analytics';
    /** Mirrors the generated map in sdk/go/envelope_gen.go (event.v1 Purpose enum). */
    public const PURPOSES = [
        'personalization' => 'PURPOSE_PERSONALIZATION', 'analytics' => 'PURPOSE_ANALYTICS',
        'advertising' => 'PURPOSE_ADVERTISING', 'recommendations' => 'PURPOSE_RECOMMENDATIONS',
        'measurement' => 'PURPOSE_MEASUREMENT', 'research' => 'PURPOSE_RESEARCH',
        'security' => 'PURPOSE_SECURITY', 'clean_room' => 'PURPOSE_CLEAN_ROOM',
    ];

    private string $baseUrl;
    private int $maxRetries;
    /** @var callable(float):void */
    private $sleep;
    /** @var array<string,true>|null null = unset = denied */
    private ?array $consent = null;
    private ?string $jwt = null;
    private float $jwtExp = 0;

    /**
     * @param ?string $propertyId set: $apiKey is a property secret, sent as X-Bivrotha-* headers
     * @param ?callable(float):void $sleep seconds; injectable for tests
     */
    public function __construct(
        string $baseUrl,
        private ?string $apiKey = null,
        private ?string $clientId = null,
        private ?string $clientSecret = null,
        private ?string $propertyId = null,
        int $maxRetries = 3,
        private float $timeout = 10.0,
        ?callable $sleep = null,
    ) {
        if (($apiKey ?? '') === '' && (($clientId ?? '') === '' || ($clientSecret ?? '') === '')) {
            throw new \InvalidArgumentException('apiKey or clientId+clientSecret required');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->maxRetries = max(0, $maxRetries);
        $this->sleep = $sleep ?? static fn (float $s) => usleep((int) ($s * 1e6));
    }

    /** Replaces the granted purposes. Until called, every send is dropped. */
    public function setConsent(array $purposes): void
    {
        $this->consent = array_fill_keys(array_map('strval', $purposes), true);
    }

    /**
     * Returns false (nothing on the wire) when the purpose is not consented.
     * The idempotency key is generated once and reused across retries.
     */
    public function track(string $event, array $props = [], array $subject = [], string $purpose = self::DEFAULT_PURPOSE): bool
    {
        if (!$this->allowed($purpose)) {
            return false;
        }
        $id = self::uuid7();
        $this->send('POST', '/v1/events', $this->envelope($id, $event, $props, $subject, $purpose), $id);
        return true;
    }

    /**
     * Each item: ['event' => ..., 'props' => ?, 'subject' => ?, 'purpose' => ?]. Sends only consented events.
     * @return int how many were sent
     */
    public function batch(array $events): int
    {
        $items = [];
        foreach ($events as $e) {
            $purpose = ($e['purpose'] ?? '') ?: self::DEFAULT_PURPOSE;
            if ($this->allowed($purpose)) {
                $items[] = $this->envelope(self::uuid7(), $e['event'], $e['props'] ?? [], $e['subject'] ?? [], $purpose);
            }
        }
        if ($items) {
            $this->send('POST', '/v1/batch', ['events' => $items], self::uuid7());
        }
        return count($items);
    }

    /** Sends the normalised raw contact over TLS; the edge tokenises it. */
    public function identify(?string $accountId = null, ?string $anonymousId = null, ?array $contact = null,
                             array $traits = [], string $purpose = self::DEFAULT_PURPOSE): bool
    {
        if (!$this->allowed($purpose)) {
            return false;
        }
        $ids = [];
        foreach (self::normalizeContact($contact ?? []) as $kind => $value) {
            $ids[] = ['kind' => $kind, 'value' => $value];
        }
        $id = self::uuid7();
        $subject = ['accountId' => $accountId, 'anonymousId' => $anonymousId];
        $this->send('POST', '/v1/identify', $this->envelope($id, 'identify', $traits, $subject, $purpose, $ids), $id);
        return true;
    }

    public function features(string $subject, array $patterns, string $purpose): ?array
    {
        $q = http_build_query(['names' => implode(',', $patterns), 'purpose' => $purpose]);
        return $this->send('GET', '/v1/profiles/' . rawurlencode($subject) . '/features?' . $q);
    }

    /** The one recommend body (docs/recommendations.md); $extra carries strategy, itemId, candidateIds, seenIds, filters, rules, fields. */
    public function recommend(?string $slot = null, ?string $catalog = null, ?string $subject = null, ?int $limit = null, ?string $purpose = null, array $extra = []): ?array
    {
        $body = array_filter(array_merge($extra, compact('subject', 'slot', 'catalog', 'limit', 'purpose')), static fn ($v) => $v !== null);
        return $this->send('POST', '/v1/recommend', $body);
    }

    /** Lowercase/trim email, E.164-ish phone. The edge tokenises; nothing is hashed client-side. */
    public static function normalizeContact(array $c): array
    {
        $out = [];
        if (($c['email'] ?? '') !== '') {
            $out['email'] = strtolower(trim($c['email']));
        }
        if (($c['phone'] ?? '') !== '') {
            $d = preg_replace('/[^\d+]/', '', $c['phone']);
            $out['phone'] = str_starts_with($d, '+') ? '+' . str_replace('+', '', substr($d, 1)) : $d;
        }
        return $out;
    }

    /** UUIDv7 (the edge requires v7 event ids). */
    public static function uuid7(): string
    {
        $b = substr(pack('J', (int) floor(microtime(true) * 1000)), 2) . random_bytes(10);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x70);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    public function token(): string
    {
        if (($this->apiKey ?? '') !== '') {
            return $this->apiKey;
        }
        if ($this->jwt !== null && $this->jwtExp - 30 > microtime(true)) {
            return $this->jwt;
        }
        $form = http_build_query(['grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret]);
        [$status, $raw] = $this->http('POST', '/v1/oauth/token', $form, ['content-type' => 'application/x-www-form-urlencoded']);
        if ($status >= 300) {
            throw new BivrothaException($status, 'token request failed');
        }
        $j = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->jwt = $j['access_token'];
        $this->jwtExp = microtime(true) + $j['expires_in'];
        return $this->jwt;
    }

    private function allowed(string $purpose): bool
    {
        return isset($this->consent[$purpose === '' ? self::DEFAULT_PURPOSE : $purpose]);
    }

    /** Proto-JSON event.v1.Envelope. The scoped id falls back to anonymous/account id, then the event id. */
    private function envelope(string $id, string $name, array $props, array $subject, string $purpose, array $ids = []): array
    {
        $purpose = $purpose === '' ? self::DEFAULT_PURPOSE : $purpose;
        $acct = (string) ($subject['accountId'] ?? '');
        $wire = ['propertyIdScoped' => ((string) ($subject['anonymousId'] ?? '')) ?: ($acct ?: $id)];
        if ($acct !== '') {
            $wire['accountId'] = $acct;
        }
        if ($ids) {
            $wire['identifiers'] = $ids;
        }
        return [
            'eventId' => $id, 'eventName' => $name, 'schemaVersion' => 1,
            'occurredAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'subject' => $wire, 'purposes' => [self::PURPOSES[$purpose] ?? $purpose],
            'attributes' => (object) $props, // {} not [] when empty
            'provenance' => ['sdk' => 'bivrotha-php', 'sdkVersion' => self::VERSION],
        ];
    }

    private function send(string $method, string $path, ?array $body = null, ?string $idem = null): ?array
    {
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        for ($attempt = 0; ; $attempt++) {
            $last = $attempt >= $this->maxRetries;
            $h = $this->propertyId !== null
                ? ['x-bivrotha-property' => $this->propertyId, 'x-bivrotha-secret' => (string) $this->apiKey]
                : ['authorization' => 'Bearer ' . $this->token()];
            if ($payload !== null) {
                $h['content-type'] = 'application/json';
            }
            if ($idem !== null) {
                $h['idempotency-key'] = $idem;
            }
            [$status, $raw] = $this->http($method, $path, $payload, $h);
            if ($status === 0) { // transport error
                if ($last) {
                    throw new \RuntimeException("bivrotha: {$method} {$path}: {$raw}");
                }
            } elseif ($status < 300) {
                return $raw === '' || $status === 204 ? null : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } elseif (!($status === 429 || $status >= 500) || $last) {
                throw new BivrothaException($status, $raw);
            }
            ($this->sleep)(mt_rand() / mt_getrandmax() * min(5.0, 0.1 * 2 ** $attempt));
        }
    }

    /** @return array{int,string} status (0 on transport error) and body */
    private function http(string $method, string $path, ?string $payload, array $headers): array
    {
        $lines = ['connection: close'];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => $lines, 'content' => $payload ?? '',
            'timeout' => $this->timeout, 'ignore_errors' => true, 'follow_location' => 0, 'protocol_version' => 1.1,
        ]]);
        $fp = @fopen($this->baseUrl . $path, 'rb', false, $ctx);
        if ($fp === false) {
            return [0, error_get_last()['message'] ?? 'request failed'];
        }
        $resHeaders = stream_get_meta_data($fp)['wrapper_data'] ?? [];
        $raw = (string) stream_get_contents($fp);
        fclose($fp);
        if (!preg_match('#^HTTP/\S+ (\d{3})#', (string) ($resHeaders[0] ?? ''), $m)) {
            return [0, 'malformed response'];
        }
        return [(int) $m[1], $raw];
    }
}
