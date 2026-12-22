<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * Bivrotha server SDK (no runtime deps). Mirrors sdk/go: same routes, retries and envelope.
 *
 * Consent is fail-closed: nothing is sent until setConsent() is called, and only
 * events whose purpose is granted leave the process.
 */
class Client
{
    use Admin;
    use AdminGen;

    public const VERSION = '0.5.0';
    public const DEFAULT_PURPOSE = 'analytics';
    /** Client credentials are exchanged at the management app, not the edge (C7). */
    public const DEFAULT_TOKEN_URL = 'https://app.bivrotha.com/api/oauth/token';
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
    /** @var array{0:array<string,array>,1:?string,2:string,3:float}|null flags, environment, etag, fetched at */
    private ?array $flags = null;
    /** @var array<string,true> */
    private array $exposed = [];
    private ?string $outbox;
    /** The incoming request's traceparent (setTraceparent), attached to every event that has none of its own. */
    private ?string $traceparent = null;
    /** Seconds a waiting write may take beyond the client timeout. */
    private float $extraTimeout = 0.0;

    public const DEFAULT_EDGE_URL = 'https://edge.bivrotha.com';

    /**
     * The variables the CLI, the MCP server and every server SDK share (CLI-1): BIVROTHA_<name>
     * wins; NET_<name> is the deprecated pre-rename spelling. Empty counts as unset.
     */
    public static function envDefault(string $name): ?string
    {
        $keys = ["BIVROTHA_$name", "NET_$name"];
        if ($name === 'TOKEN') {
            $keys[] = 'NET_API_TOKEN';
        }
        foreach ($keys as $k) {
            $v = getenv($k);
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        return null;
    }

    /**
     * @param ?string $propertyId set: $apiKey is a property secret, sent as X-Bivrotha-* headers
     * @param ?callable(float):void $sleep seconds; injectable for tests
     */
    public function __construct(
        ?string $baseUrl = null,
        private ?string $apiKey = null,
        private ?string $clientId = null,
        private ?string $clientSecret = null,
        private ?string $propertyId = null,
        int $maxRetries = 3,
        private float $timeout = 10.0,
        ?callable $sleep = null,
        private string $tokenUrl = self::DEFAULT_TOKEN_URL,
        private float $flagsTtl = 30.0,
        private ?string $environment = null,
        ?string $offlineDir = null,
        private ?string $org = null, // sent as ?orgId on management calls; default BIVROTHA_ORG
    ) {
        // Offline outbox: sends that fail transiently are kept on disk and replayed in order.
        $this->outbox = $offlineDir === null ? null : rtrim($offlineDir, '/') . '/bivrotha-outbox.jsonl';
        // Unset baseUrl, apiKey and propertyId come from the variables the CLI and MCP server read.
        $baseUrl ??= self::envDefault('EDGE_URL') ?? self::DEFAULT_EDGE_URL;
        if ($this->apiKey === null && ($clientId ?? '') === '') {
            $this->apiKey = self::envDefault('API_KEY');
        }
        $this->propertyId ??= self::envDefault('PROPERTY_ID');
        $this->org ??= self::envDefault('ORG');
        $noCreds = ($clientId ?? '') === '' || ($clientSecret ?? '') === '';
        if (($this->apiKey ?? '') === '' && $noCreds) {
            throw new \InvalidArgumentException('apiKey or clientId+clientSecret required');
        }
        // Credential kind by prefix (DX-11): a server SDK takes a bvk_ secret key. Never prints the key.
        if (($this->apiKey ?? '') !== '' && !str_starts_with($this->apiKey, 'bvk_')) {
            trigger_error('bivrotha: apiKey: expected a bvk_ secret key', E_USER_WARNING);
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
    public function track(string $event, array $props = [], array $subject = [], string $purpose = self::DEFAULT_PURPOSE, ?string $traceparent = null): bool
    {
        if (!$this->allowed($purpose)) {
            return false;
        }
        $id = self::uuid7();
        $this->deliver(Routes::EVENTS, $this->envelope($id, $event, $props, $subject, $purpose, [], $traceparent), $id);
        return true;
    }

    /**
     * Sends the event now and waits for the engine to settle it (POST /v1/events?wait=processed, EV-19): the
     * Receipts say `fate()` (processed, queued when the time ran out, ...), `reached`, `waitedMs` and `skipped`
     * ('busy'). $timeoutMs is 100 to 10000 (null = the edge's default); the HTTP timeout grows by it. null without consent.
     */
    public function waitProcessed(string $event, array $props = [], array $subject = [], string $purpose = self::DEFAULT_PURPOSE,
                                  ?int $timeoutMs = null, ?string $traceparent = null): ?Receipts
    {
        if (!$this->allowed($purpose)) {
            return null;
        }
        $id = self::uuid7();
        $q = 'wait=processed' . ($timeoutMs ? '&timeoutMs=' . $timeoutMs : '');
        $this->extraTimeout = ($timeoutMs ?? 2000) / 1000;
        try {
            $r = $this->send('POST', Routes::EVENTS . '?' . $q, $this->envelope($id, $event, $props, $subject, $purpose, [], $traceparent), $id);
        } finally {
            $this->extraTimeout = 0.0;
        }
        return new Receipts($r ?? []);
    }

    /**
     * W3C trace context of the request being served (DX-107), e.g. $_SERVER['HTTP_TRACEPARENT']: attached to
     * every event tracked afterwards that has no traceparent of its own. An invalid value clears it.
     */
    public function setTraceparent(?string $traceparent): void
    {
        $this->traceparent = self::validTraceparent($traceparent);
    }

    /** The traceparent when it is valid W3C trace context (lowercase hex, version not ff, ids not all zero), else null. */
    public static function validTraceparent(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(?!ff-)[0-9a-f]{2}-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/D', $v, $m)
            || trim($m[1], '0') === '' || trim($m[2], '0') === '') {
            return null;
        }
        return $v;
    }

    /**
     * Deterministic event id (EV-18): a UUIDv5 whose namespace is UUIDv5(DNS namespace, $namespace) and whose
     * name is $parts joined with U+001F (UTF-8). The same facts give the same id in every SDK, so a fact
     * reported twice is one event. Parts must not contain U+001F.
     */
    public static function eventIdFrom(string $namespace, string ...$parts): string
    {
        if ($namespace === '') {
            throw new \InvalidArgumentException('eventIdFrom: namespace must be a non-empty string');
        }
        $uuid5 = static function (string $ns, string $name): string {
            $b = substr(sha1($ns . $name, true), 0, 16);
            $b[6] = chr(ord($b[6]) & 0x0f | 0x50);
            $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
            return $b;
        };
        $h = bin2hex($uuid5($uuid5((string) hex2bin('6ba7b8109dad11d180b400c04fd430c8'), $namespace), implode("\x1f", $parts)));
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /**
     * Each item: ['event' => ..., 'props' => ?, 'subject' => ?, 'purpose' => ?, 'traceparent' => ?]. Sends only
     * consented events. $defaults are the fields the events share (context, consentRef, sentAt, provenance, subject,
     * purposes, test), sent once as the body's `defaults`; the edge applies them to each event that lacks them (EV-20).
     * $atomic: all or nothing (?atomic=1), one rejected event fails the call with a 400.
     * @return int how many were sent
     */
    public function batch(array $events, ?array $defaults = null, bool $atomic = false): int
    {
        return $this->batchReceipts($events, $defaults, $atomic)[0];
    }

    /**
     * Like batch(), and the edge's answer too: [count, ?Receipts] (`replayed`, `payloadMismatches`, the duplicate
     * receipts). Receipts is null when nothing was sent, or when the offline outbox kept the request.
     * @return array{0:int,1:?Receipts}
     */
    public function batchReceipts(array $events, ?array $defaults = null, bool $atomic = false): array
    {
        $items = [];
        foreach ($events as $e) {
            $purpose = ($e['purpose'] ?? '') ?: self::DEFAULT_PURPOSE;
            if ($this->allowed($purpose)) {
                $items[] = $this->envelope(self::uuid7(), $e['event'], $e['props'] ?? [], $e['subject'] ?? [], $purpose, [], $e['traceparent'] ?? null);
            }
        }
        $r = null;
        if ($items) {
            $body = ['events' => $items] + ($defaults ? ['defaults' => $defaults] : []);
            $r = $this->deliver(Routes::BATCH . ($atomic ? '?atomic=1' : ''), $body, self::uuid7());
        }
        return [count($items), $r === null ? null : new Receipts($r)];
    }

    /**
     * Bulk-loads history (POST /v1/import, 1000 events per request, ids derived from what each row says so a re-run
     * is all duplicates). Each item: ['event', 'occurredAt' (string or DateTimeInterface), 'props'?, 'subject'?,
     * 'purpose'?, 'eventId'?]. $effects: what the rows may trigger ('profile_only' by default, 'all' = like live).
     * Receipts add the chunks up; `notSent` counts rows dropped for lack of consent; `replayed` is true when every chunk was.
     */
    public function importEvents(array $events, ?string $effects = null, ?array $defaults = null, bool $atomic = false): Receipts
    {
        $items = array_values(array_filter($events, fn ($e) => $this->allowed(($e['purpose'] ?? '') ?: self::DEFAULT_PURPOSE)));
        $tot = ['replayed' => false, 'events' => []];
        $replayed = 0;
        $chunks = array_chunk($items, 1000);
        $q = self::query(['atomic' => $atomic ? '1' : null, 'effects' => $effects]);
        foreach ($chunks as $chunk) {
            $rows = [];
            foreach ($chunk as $e) {
                $at = $e['occurredAt'];
                $atText = $at instanceof \DateTimeInterface ? $at->format('Y-m-d\TH:i:s.v\Z') : (string) $at;
                $id = $e['eventId'] ?? self::eventIdFrom('bivrotha.import', $e['event'], $atText,
                    self::canonicalJson($e['subject'] ?? new \stdClass), self::canonicalJson($e['props'] ?? new \stdClass));
                $iso = (new \DateTimeImmutable($atText))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
                $rows[] = $this->envelope($id, $e['event'], $e['props'] ?? [], $e['subject'] ?? [], ($e['purpose'] ?? '') ?: self::DEFAULT_PURPOSE, [], $e['traceparent'] ?? null, $iso);
            }
            $r = $this->send('POST', Routes::BULK_IMPORT . ($q === '' ? '' : '?' . $q), ['events' => $rows] + ($defaults ? ['defaults' => $defaults] : []), self::uuid7()) ?? [];
            foreach (['accepted', 'quarantined', 'duplicate', 'test', 'rejected', 'valid', 'anonymous', 'sampled', 'overBudget', 'payloadMismatches'] as $k) {
                $tot[$k] = ($tot[$k] ?? 0) + (int) ($r[$k] ?? 0);
            }
            $tot['events'] = array_merge($tot['events'], $r['events'] ?? []);
            $replayed += ($r['replayed'] ?? false) ? 1 : 0;
        }
        $tot['replayed'] = $chunks && $replayed === count($chunks);
        return new Receipts($tot, count($events) - count($items));
    }

    /** JSON with object keys sorted at every level: equal values give equal text (the import id rule). */
    private static function canonicalJson(mixed $v): string
    {
        if (is_object($v)) {
            $v = (array) $v;
        }
        if (is_array($v)) {
            if (array_is_list($v) && $v !== []) {
                return '[' . implode(',', array_map([self::class, 'canonicalJson'], $v)) . ']';
            }
            ksort($v);
            $o = [];
            foreach ($v as $k => $x) {
                $o[] = json_encode((string) $k, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ':' . self::canonicalJson($x);
            }
            return '{' . implode(',', $o) . '}';
        }
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        $this->deliver(Routes::IDENTIFY, $this->envelope($id, 'identify', $traits, $subject, $purpose, $ids), $id);
        return true;
    }

    /**
     * Withdraws purposes (all when null) for $subject: collection stops and derived data is dropped.
     * $erase also deletes the subject's raw events, like a deletion request.
     */
    public function revoke(string $subject, ?array $purposes = null, bool $erase = false): ?array
    {
        $body = ['subject' => $subject];
        if ($purposes !== null) {
            $body['purposes'] = array_map(static fn ($p) => self::PURPOSES[$p] ?? $p, $purposes);
        }
        if ($erase) {
            $body['erase'] = true;
        }
        return $this->send('POST', Routes::CONSENT_REVOKE, $body, self::uuid7());
    }

    /**
     * Stored consent of the person the subject belongs to (all linked ids): ['subject', 'ids', 'found',
     * 'purposes', 'denied', 'answers', 'receipts'].
     */
    public function consentGet(string $subject): ?array
    {
        return $this->send('GET', self::subjectPath(Routes::CONSENT, $subject));
    }

    /** GET /consent/tombstones: the erase tombstone of a subject (active or lifted). */
    public function getTombstone(string $subject): ?array
    {
        return $this->send('GET', $this->mgmt('/consent/tombstones', ['subject' => $subject]));
    }

    /** DELETE /consent/tombstones: lifts the tombstone; the reason is kept in the audit log. */
    public function liftTombstone(string $subject, string $reason): ?array
    {
        return $this->send('DELETE', $this->mgmt('/consent/tombstones', ['subject' => $subject]), ['reason' => $reason]);
    }

    /** Management jobs: list, get, cancel, wait. */
    public function jobs(): Jobs
    {
        return new Jobs(fn (string $m, string $p, array $q, ?array $b) => $this->send($m, $this->mgmt($p, $q), $b), $this->sleep);
    }

    /**
     * Replays the offline outbox in order; stops at the first transient failure. A permanent 4xx
     * drops that entry. Returns how many entries are still waiting.
     */
    public function flushOffline(): int
    {
        if ($this->outbox === null || !is_file($this->outbox)) {
            return 0;
        }
        $fh = fopen($this->outbox, 'c+');
        flock($fh, LOCK_EX);
        $items = [];
        while (($line = fgets($fh)) !== false) {
            if (trim($line) !== '') {
                $items[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }
        $left = [];
        foreach ($items as $i => $it) {
            try {
                $this->send('POST', $it['path'], $it['body'], $it['idem']);
            } catch (BivrothaException $e) {
                if ($e->retryable()) {
                    $left = array_slice($items, $i);
                    break;
                }
            } catch (\RuntimeException) {
                $left = array_slice($items, $i);
                break;
            }
        }
        ftruncate($fh, 0);
        rewind($fh);
        foreach ($left as $x) {
            fwrite($fh, json_encode($x, JSON_UNESCAPED_SLASHES) . "\n");
        }
        flock($fh, LOCK_UN);
        fclose($fh);
        return count($left);
    }

    /** Fetches the flag document now (conditional on the last ETag). */
    public function refreshFlags(): array
    {
        $h = $this->authHeaders();
        if ($this->flags !== null && $this->flags[2] !== '') {
            $h['if-none-match'] = $this->flags[2];
        }
        [$status, $raw, $etag] = $this->http('GET', $this->baseUrl . Routes::FLAGS, null, $h);
        if ($status === 304 && $this->flags !== null) {
            $this->flags[3] = microtime(true);
            return $this->flags[0];
        }
        if ($status === 0) {
            throw new \RuntimeException("bivrotha: GET /v1/flags: {$raw}");
        }
        if ($status >= 300) {
            throw BivrothaException::fromResponse($status, $raw);
        }
        $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $map = [];
        foreach ($doc['flags'] ?? [] as $f) {
            $map[$f['key']] = $f;
        }
        $this->flags = [$map, $doc['environment'] ?? null, $etag, microtime(true)];
        return $map;
    }

    /**
     * ['variant', 'value', 'exposure', 'reason']. $subject should be the account id once known.
     * Without the personalization purpose, or for an unknown flag, the fallback. One $exposure
     * event is logged per subject, flag and variant.
     */
    public function flagDecision(string $key, ?string $subject, array $segments = [], array $traits = [],
                                 string $fallback = 'control'): array
    {
        $miss = ['variant' => $fallback, 'value' => $fallback, 'exposure' => false];
        if (!$this->allowed('personalization')) {
            return $miss + ['reason' => 'no_consent'];
        }
        try {
            if ($this->flags === null || microtime(true) - $this->flags[3] >= $this->flagsTtl) {
                $this->refreshFlags();
            }
        } catch (\RuntimeException | \JsonException) {
            if ($this->flags === null) {
                return $miss + ['reason' => 'unknown_flag'];
            }
        }
        $f = $this->flags[0][$key] ?? null;
        if ($f === null) {
            return $miss + ['reason' => 'unknown_flag'];
        }
        $d = Flags::evaluate($f, [
            'subject' => $subject, 'personalization' => true, 'segments' => $segments, 'traits' => $traits,
            'environment' => $this->environment ?? $this->flags[1], 'now' => (int) floor(microtime(true) * 1000),
        ]);
        if ($d['exposure'] && ($subject ?? '') !== '') {
            $this->expose($key, $d['variant'], $subject, (int) ($f['epoch'] ?? 0));
        }
        return $d +['reason' => $d['exposure'] ? 'evaluated' : 'default'];
    }

    public function flag(string $key, ?string $subject, array $segments = [], array $traits = [],
                         string $fallback = 'control'): string
    {
        return $this->flagDecision($key, $subject, $segments, $traits, $fallback)['variant'];
    }

    /** Typed value: $fallback without consent, for an unknown flag or a value of another type. */
    public function flagValue(string $key, ?string $subject, mixed $fallback, array $segments = [],
                              array $traits = []): mixed
    {
        $d = $this->flagDecision($key, $subject, $segments, $traits);
        $v = in_array($d['reason'], ['evaluated', 'default'], true) ? $d['value'] : null;
        if ($v === null || $fallback === null) {
            return $v ?? $fallback;
        }
        if (is_bool($fallback) || is_bool($v)) {
            return is_bool($v) && is_bool($fallback) ? $v : $fallback;
        }
        if (is_int($fallback) || is_float($fallback)) {
            return is_int($v) || is_float($v) ? $v : $fallback;
        }
        return get_debug_type($v) === get_debug_type($fallback) ? $v : $fallback;
    }

    public function features(string $subject, array $patterns, string $purpose): ?array
    {
        $q = http_build_query(['keys' => implode(',', $patterns), 'purpose' => $purpose]);
        return $this->send('GET', self::subjectPath(Routes::PROFILE_FEATURES, $subject) . '?' . $q);
    }

    /**
     * The profile document (PRO-1); an unknown subject is ['known' => false], not an error.
     * $include and $keys narrow it; $explain adds why each value is there (PRO-4).
     */
    public function profile(
        string $subject,
        string $purpose = 'personalization',
        ?array $include = null,
        ?array $keys = null,
        bool $explain = false
    ): array {
        $q = ['purpose' => $purpose];
        if ($include) {
            $q['include'] = implode(',', $include);
        }
        if ($keys) {
            $q['keys'] = implode(',', $keys);
        }
        if ($explain) {
            $q['explain'] = '1';
        }
        try {
            $path = self::subjectPath(Routes::PROFILE, $subject) . '?' . http_build_query($q);
            return $this->send('GET', $path) ?? [];
        } catch (BivrothaException $e) {
            if ($e->status === 404) {
                return ['known' => false];
            }
            throw $e;
        }
    }

    public function getPreferences(string $subject): array
    {
        return $this->send('GET', self::subjectPath(Routes::PROFILE_PREFERENCES, $subject)) ?? [];
    }

    /** Stated preferences (PREF-1); null as a value clears that key. Needs personalization. */
    public function setPreferences(string $subject, array $values): bool
    {
        if (!$this->allowed('personalization')) {
            return false;
        }
        $path = self::subjectPath(Routes::PROFILE_PREFERENCES, $subject);
        $this->send('PUT', $path, ['values' => (object) $values], self::uuid7());
        return true;
    }

    /**
     * Sets the `sizes` preference: the person's sizes per garment domain and sizing system.
     *
     * @param list<SizeEntry> $sizes
     */
    public function setSizes(string $subject, array $sizes): bool
    {
        return $this->setPreferences($subject, ['sizes' => array_map(static fn (SizeEntry $s) => $s->toArray(), $sizes)]);
    }

    public function clearPreferences(string $subject): array
    {
        return $this->send('DELETE', self::subjectPath(Routes::PROFILE_PREFERENCES, $subject)) ?? [];
    }

    /**
     * Joins an anonymous id to an account at login (ID-2) and says what happened:
     * ['profileId', 'merged', 'accountWasKnown', 'eventsMoved']. null without consent; a
     * shared-device clash throws BivrothaException 409 identity_conflict.
     */
    public function alias(
        string $anonymousId,
        string $accountId,
        string $purpose = 'personalization'
    ): ?array {
        if (!$this->allowed($purpose)) {
            return null;
        }
        $body = ['anonymousId' => $anonymousId, 'accountId' => $accountId];
        return $this->send('POST', Routes::ALIAS, $body);
    }

    /**
     * Joins many anonymous ids to accounts (POST /v1/alias/batch), 1000 pairs per request: longer lists are sent in
     * chunks and the answers joined, `index` counting over the whole list. Each pair is ['anonymousId', 'accountId',
     * 'observedAt'? (string or DateTimeInterface)] and is answered on its own, so one conflict never fails the others.
     * With $dryRun nothing changes and each row says what would happen. Returns ['results', 'counts', 'dryRun'];
     * null without personalization consent (nothing sent), like alias().
     */
    public function aliasBatch(array $pairs, bool $dryRun = false, string $purpose = 'personalization'): ?array
    {
        if (!$this->allowed($purpose)) {
            return null;
        }
        $out = ['results' => [], 'counts' => array_fill_keys(['merged', 'linked', 'noop', 'denied', 'conflict', 'frozen', 'invalid'], 0), 'dryRun' => $dryRun];
        foreach (array_chunk(array_values($pairs), 1000) as $i => $chunk) {
            $rows = array_map(static function ($p) {
                $row = ['anonymousId' => $p['anonymousId'], 'accountId' => $p['accountId']];
                if (isset($p['observedAt'])) {
                    $at = $p['observedAt'];
                    $row['observedAt'] = $at instanceof \DateTimeInterface ? $at->format('Y-m-d\TH:i:s.v\Z') : (string) $at;
                }
                return $row;
            }, $chunk);
            $r = $this->send('POST', Routes::ALIAS_BATCH, ['pairs' => $rows] + ($dryRun ? ['dryRun' => true] : [])) ?? [];
            foreach ($r['results'] ?? [] as $x) {
                $x['index'] = (int) ($x['index'] ?? 0) + $i * 1000;
                $out['results'][] = $x;
            }
            foreach ($out['counts'] as $k => $n) {
                $out['counts'][$k] = $n + (int) ($r['counts'][$k] ?? 0);
            }
        }
        return $out;
    }

    /** Did it arrive: ['event' => ['id', 'status', 'reason', ...]]. */
    public function eventFate(string $eventId): ?array
    {
        return $this->send('GET', str_replace('{id}', rawurlencode($eventId), Routes::EVENT_FATE));
    }

    /** Newest events of the property in any lane, by status and subject (P0-3). */
    public function recentEvents(
        ?string $status = null,
        ?string $subject = null,
        ?int $limit = null
    ): ?array {
        $q = self::query(compact('status', 'subject', 'limit'));
        return $this->send('GET', $q === '' ? Routes::EVENTS : Routes::EVENTS . '?' . $q);
    }

    /** Changes after $after (PRO-10): ['changes', 'next']. $names 'legacy': segment_* kinds. */
    public function changes(
        ?string $after = null,
        ?string $subject = null,
        ?int $limit = null,
        ?string $names = null
    ): ?array {
        $q = self::query(compact('after', 'subject', 'limit', 'names'));
        return $this->send('GET', Routes::PROFILE_CHANGES . '?' . $q);
    }

    /**
     * Follows the SSE change stream, calling $onChange per change, reconnecting from the last id
     * with jittered backoff until $stop returns true. A 4xx other than 429 throws.
     *
     * @param callable(array):void $onChange
     * @param ?callable():bool $stop
     */
    public function changeStream(
        callable $onChange,
        ?string $after = null,
        ?string $subject = null,
        ?string $names = null,
        ?callable $stop = null
    ): void {
        $stop ??= static fn () => false;
        $backoff = 1.0;
        while (!$stop()) {
            $q = self::query(compact('after', 'subject', 'names'));
            $lines = ['connection: close', 'accept: text/event-stream'];
            foreach ($this->authHeaders() as $k => $v) {
                $lines[] = "{$k}: {$v}";
            }
            $ctx = stream_context_create(['http' => [
                'method' => 'GET', 'header' => $lines, 'ignore_errors' => true,
                'timeout' => max($this->timeout, 90.0), 'follow_location' => 0,
                'protocol_version' => 1.1,
            ]]);
            $fp = @fopen($this->baseUrl . Routes::PROFILE_CHANGES_STREAM . '?' . $q, 'rb', false, $ctx);
            if ($fp !== false) {
                $head = (string) (stream_get_meta_data($fp)['wrapper_data'][0] ?? '');
                $status = preg_match('#^HTTP/\S+ (\d{3})#', $head, $m) ? (int) $m[1] : 0;
                if ($status >= 400 && $status < 500 && $status !== 429) {
                    $body = (string) stream_get_contents($fp);
                    fclose($fp);
                    throw BivrothaException::fromResponse($status, $body);
                }
                $parser = new Sse();
                while ($status === 200 && !feof($fp) && !$stop()) {
                    $chunk = fread($fp, 8192);
                    if ($chunk === false) {
                        break;
                    }
                    foreach ($parser->feed($chunk) as $ev) {
                        if ($ev['event'] !== 'change') {
                            continue;
                        }
                        $ch = json_decode($ev['data'], true, 512, JSON_THROW_ON_ERROR);
                        $after = $ev['id'] !== '' ? $ev['id'] : (string) ($ch['id'] ?? '');
                        $backoff = 1.0;
                        $onChange($ch);
                    }
                }
                fclose($fp);
            }
            if ($stop()) {
                return;
            }
            ($this->sleep)($backoff / 2 + mt_rand() / mt_getrandmax() * $backoff);
            $backoff = min($backoff * 2, 30.0);
        }
    }

    // Management API (EV-10, REC-3): the host the token URL points at, like the py SDK.
    private function mgmt(string $path, array $q = []): string
    {
        $url = rtrim(explode('/api/oauth/token', $this->tokenUrl, 2)[0], '/') . '/api/v1' . $path;
        // `environment` selects the data space (prod is the default and is not sent); a per-call value wins.
        $env = $this->environment === 'prod' ? null : $this->environment;
        $qs = http_build_query(array_filter(['orgId' => $q['orgId'] ?? $this->org, 'environment' => $q['environment'] ?? $env] + $q, static fn ($v) => $v !== null && $v !== ''));
        return $qs === '' ? $url : $url . '?' . $qs;
    }

    /**
     * Every item of a management list ('/audiences', '/aspects', ...), fetched lazily page by page until
     * nextCursor is null. The query (sort, limit, search, filter[field]) is kept; the caller's array is a copy.
     */
    public function paginate(string $path, array $query = []): \Generator
    {
        while (true) {
            $page = $this->send('GET', $this->mgmt($path, $query)) ?? [];
            foreach (['items', 'rows', 'members', 'nodes', 'profiles'] as $k) {
                if (isset($page[$k])) {
                    yield from $page[$k];
                    break;
                }
            }
            $next = $page['nextCursor'] ?? $page['next'] ?? null; // profile export answers `next`
            if ($next === null) {
                return;
            }
            $query['cursor'] = $next;
        }
    }

    /** The aspect catalogue: list, all, get, domains, setOverride, clearOverride. */
    public function aspects(): Aspects
    {
        return new Aspects(
            fn (string $m, string $p, array $q, ?array $b) => $this->send($m, $this->mgmt($p, $q), $b),
            fn (string $p, array $q) => $this->paginate($p, $q),
        );
    }

    /** GET /billing: plan, period, usage and devLookups ['used', 'limit']. */
    public function billing(): ?array
    {
        return $this->send('GET', $this->mgmt('/billing'));
    }

    /**
     * POST /schemas/vocabulary -> ['vocabulary', 'events' => [['eventName', 'status', 'error'?]]]. $merge also adds
     * the vocabulary's missing optional fields to events the org already registered.
     */
    public function installVocabulary(string $version = 'v1', bool $merge = false, ?string $pack = null): ?array
    {
        return $this->send('POST', $this->mgmt('/schemas/vocabulary', ['version' => $version, 'merge' => $merge ? 'true' : null, 'pack' => $pack]));
    }

    /**
     * The rows of a done bulk run, read from the NDJSON of its result link (no credential is sent to it).
     * Throws `bulk_not_done` while the run has no link.
     *
     * @return list<array>
     */
    public function recommendBulkDownload(string $id): array
    {
        $run = $this->recommendBulkGet($id) ?? [];
        if (empty($run['resultUrl'])) {
            throw new BivrothaException(409, json_encode(['error' => 'bulk_not_done', 'message' => "run {$id} is " . ($run['status'] ?? '?')]));
        }
        [$status, $raw] = $this->http('GET', $run['resultUrl'], null, []);
        if ($status >= 300 || $status === 0) {
            throw new BivrothaException($status, "bulk results: HTTP {$status}");
        }
        return array_map(static fn ($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR), array_values(array_filter(explode("\n", $raw), static fn ($l) => trim($l) !== '')));
    }

    /** DELETE /events by subject, event id or time range; $dryRun counts without deleting. */
    public function deleteEvents(?string $subject = null, ?string $eventId = null, ?string $from = null,
                                 ?string $to = null, ?string $eventName = null, bool $dryRun = false): ?array
    {
        if (!$subject && !$eventId && !$from && !$to) {
            throw new \InvalidArgumentException('subject, eventId or a time range required');
        }
        return $this->send('DELETE', $this->mgmt('/events', [
            'subject' => $subject, 'eventId' => $eventId, 'from' => $from, 'to' => $to,
            'eventName' => $eventName, 'propertyId' => $this->propertyId, 'dryRun' => $dryRun ? 'true' : null,
        ]), null, self::uuid7());
    }

    /** POST /events/refunds: full refund when $amount (a decimal string) is null. */
    public function refund(string $eventId, string $reason, ?string $amount = null, ?string $currency = null): ?array
    {
        $body = array_filter(['eventId' => $eventId, 'reason' => $reason, 'amount' => $amount, 'currency' => $currency],
            static fn ($v) => $v !== null);
        return $this->send('POST', $this->mgmt('/events/refunds'), $body, self::uuid7());
    }

    /** GET /events/refunds, optionally for one purchase. */
    public function refunds(?string $eventId = null): ?array
    {
        return $this->send('GET', $this->mgmt('/events/refunds', ['eventId' => $eventId]));
    }

    /** PUT /catalogs/items in chunks of 1000. mode "replace" over more than one chunk uses a replace
     *  session: nothing is deleted until commit; a failed chunk aborts it. $effects 'profile_only' or 'none'
     *  (MK-44) stores the items without letting their changes start journeys (a history load); 'all' or null sends nothing. */
    public function catalogUpsert(array $items, string $catalog = 'default', string $mode = 'upsert', ?string $effects = null): array
    {
        if (!$items) {
            return ['upserted' => 0];
        }
        $url = $this->mgmt('/catalogs/items');
        $rid = null;
        if ($mode === 'replace' && count($items) > 1000) {
            $rid = $this->send('POST', $this->mgmt('/catalogs/items/replace'), ['catalog' => $catalog], self::uuid7())['replaceId'];
        }
        $upserted = 0;
        $deleted = null;
        try {
            foreach (array_chunk($items, 1000) as $chunk) {
                $body = ['catalog' => $catalog, 'mode' => $mode, 'items' => $chunk];
                if ($rid !== null) {
                    $body['replaceId'] = $rid;
                }
                if ($effects === 'profile_only' || $effects === 'none') {
                    $body['effects'] = $effects;
                }
                $r = $this->send('PUT', $url, $body, self::uuid7()) ?? [];
                $upserted += $r['upserted'] ?? 0;
                $deleted = $r['deleted'] ?? $deleted;
            }
            if ($rid !== null) {
                $deleted = $this->send('POST', $this->mgmt('/catalogs/items/replace/commit'), ['catalog' => $catalog, 'replaceId' => $rid], self::uuid7())['deleted'];
            }
        } catch (\Throwable $e) {
            if ($rid !== null) {
                try {
                    $this->send('DELETE', $this->mgmt('/catalogs/items/replace', ['replaceId' => $rid]));
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
        return $deleted === null ? ['upserted' => $upserted] : ['upserted' => $upserted, 'deleted' => $deleted];
    }

    /** POST /catalogs/items/import (RC-27): queues an import of the file at $url; $options (catalog, format,
     *  compression, mode, replaceId, maxRejects, effects) are posted as given. */
    public function catalogImport(string $url, array $options = []): ?array
    {
        return $this->send('POST', $this->mgmt('/catalogs/items/import'), ['url' => $url] + $options, self::uuid7());
    }

    /** DELETE /catalogs/items by ids, in chunks of 1000. $reason 'sold' (MK-44) logs each delete as a sale,
     *  which starts the journeys whose entry is a sold change; the default 'removed' starts none. */
    public function catalogDelete(array $ids, string $catalog = 'default', ?string $reason = null): array
    {
        $deleted = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $body = ['catalog' => $catalog, 'ids' => $chunk] + ($reason === 'sold' ? ['reason' => 'sold'] : []);
            $deleted += ($this->send('DELETE', $this->mgmt('/catalogs/items'), $body, self::uuid7()) ?? [])['deleted'] ?? 0;
        }
        return ['catalog' => $catalog, 'deleted' => $deleted];
    }

    /** GET /catalogs/changes (MK-44): what the catalog log detected (created, price_dropped, back_in_stock,
     *  sold, ...), oldest first. Page with $after (the last changeId read); nextAfter is set while more follow.
     *  Only the options given are sent. */
    public function catalogChanges(?string $catalog = null, ?string $kind = null, ?int $after = null, ?int $limit = null): ?array
    {
        $q = array_filter(compact('catalog', 'kind', 'after', 'limit'), static fn ($v) => $v !== null);
        return $this->send('GET', $this->mgmt('/catalogs/changes', $q));
    }

    private static function query(array $params): string
    {
        return http_build_query(array_filter($params, static fn ($v) => $v !== null));
    }

    private static function subjectPath(string $route, string $subject): string
    {
        return str_replace('{subject}', rawurlencode($subject), $route);
    }

    /**
     * Mints a visitor token (PRO-6) for the anonymous visitor this server served; their browser
     * sends it as X-Bivrotha-Visitor to read or change only that visitor's profile.
     * Returns ['token', 'header', 'subject', 'expiresAt']. $ttlSeconds: 60 to 2592000 (null = 24h).
     */
    public function visitorToken(string $subject, ?int $ttlSeconds = null): ?array
    {
        $body = ['subject' => $subject];
        if ($ttlSeconds !== null) {
            $body['ttlSeconds'] = $ttlSeconds;
        }
        return $this->send('POST', Routes::VISITOR_TOKENS, $body);
    }

    /** Who or what set each preference value (stated, inferred or network), newest first. */
    public function preferenceHistory(string $subject, int $limit = 100): ?array
    {
        $path = self::subjectPath(Routes::PREFERENCE_HISTORY, $subject) . '?limit=' . $limit;
        return $this->send('GET', $path);
    }

    /**
     * Account or group profile (PRO-12): traits merge, members replaces the list, addMembers /
     * removeMembers change it. Members are ['subject' => ..., 'role' => ...].
     */
    public function setGroup(string $groupId, array $update): ?array
    {
        $allowed = ['kind', 'traits', 'members', 'addMembers', 'removeMembers'];
        $body = array_intersect_key($update, array_flip($allowed));
        return $this->send('PUT', str_replace('{group}', rawurlencode($groupId), Routes::GROUP), $body);
    }

    /** The group rolled up from its members' consent-gated documents (default analytics). */
    public function getGroup(
        string $groupId,
        ?string $purpose = null,
        ?string $after = null,
        ?int $limit = null
    ): ?array {
        $params = array_filter(compact('purpose', 'after', 'limit'), static fn ($v) => $v !== null);
        $q = http_build_query($params);
        $path = str_replace('{group}', rawurlencode($groupId), Routes::GROUP);
        return $this->send('GET', $q === '' ? $path : $path . '?' . $q);
    }

    /**
     * The one recommend body (docs/recommendations.md); $extra carries strategy, itemId, candidateIds, candidates,
     * seenIds, filters, rules, fields. candidates: [['id' => …, 'brand' => …, 'size' => …, 'price' => 74 or
     * ['amount' => …, 'currency' => …]]]; the response's 'removed' lists ['id', 'reason'] for candidates left out.
     */
    public function recommend(?string $slot = null, ?string $catalog = null, ?string $subject = null, ?int $limit = null, ?string $purpose = null, array $extra = []): ?array
    {
        $body = array_filter(array_merge($extra, compact('subject', 'slot', 'catalog', 'limit', 'purpose')), static fn ($v) => $v !== null);
        return $this->send('POST', Routes::RECOMMEND, $body);
    }

    /**
     * What visitors like this one went on to do (POST /v1/lookalike, docs/lookalikes.md): aggregates over
     * >= 50 similar past visitors, never ids. Works from `$context` alone; nothing is attached for you.
     */
    public function lookalike(?array $context = null, ?array $subject = null, ?array $consent = null, ?string $scope = null, ?array $outcomes = null, ?bool $explain = null): ?array
    {
        $body = array_filter(compact('subject', 'context', 'consent', 'scope', 'outcomes', 'explain'), static fn ($v) => $v !== null);
        return $this->send('POST', Routes::LOOKALIKE, $body);
    }

    /** Similarity to a seed (segment, audience, list, `best_customers`): ['score' => .., 'percentile' => ..]. */
    public function lookalikeScore(string $seed, ?array $subject = null, ?array $context = null, ?bool $explain = null): ?array
    {
        if ($seed === '') {
            throw new \InvalidArgumentException('lookalikeScore: seed is required');
        }
        $body = array_filter(compact('seed', 'subject', 'context', 'explain'), static fn ($v) => $v !== null);
        return $this->send('POST', Routes::LOOKALIKE_SCORE, $body);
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
        [$status, $raw] = $this->http('POST', $this->tokenUrl, $form, ['content-type' => 'application/x-www-form-urlencoded']);
        if ($status >= 300) {
            throw new BivrothaException($status, 'token request failed');
        }
        $j = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->jwt = $j['access_token'];
        $this->jwtExp = microtime(true) + $j['expires_in'];
        return $this->jwt;
    }

    private function authHeaders(): array
    {
        return $this->propertyId !== null
            ? ['x-bivrotha-property' => $this->propertyId, 'x-bivrotha-secret' => (string) $this->apiKey]
            : ['authorization' => 'Bearer ' . $this->token()];
    }

    // AJ-83: the epoch is raised when an experiment on the flag starts or resumes; a new one sends again
    private function expose(string $key, string $variant, string $subject, int $epoch = 0): void
    {
        $k = "{$key}\0{$variant}\0{$subject}\0{$epoch}";
        if (isset($this->exposed[$k]) || !$this->allowed(self::DEFAULT_PURPOSE)) {
            return;
        }
        $this->exposed[$k] = true;
        if (count($this->exposed) > 50000) { // bounded: forget the oldest; readouts dedupe repeats
            array_shift($this->exposed);
        }
        try {
            $this->track('$exposure', ['flag' => $key, 'variant' => $variant], ['anonymousId' => $subject]);
        } catch (\RuntimeException) {
            // an exposure must never break the caller's request
        }
    }

    /**
     * POST with retries; with an offline dir a transient failure is kept on disk (with its
     * idempotency key, so a replay never double-counts) instead of thrown.
     */
    private function deliver(string $path, array $body, string $idem): ?array
    {
        try {
            $res = $this->send('POST', $path, $body, $idem);
        } catch (\RuntimeException $e) {
            if ($this->outbox === null || ($e instanceof BivrothaException && !$e->retryable())) {
                throw $e;
            }
            $line = json_encode(['path' => $path, 'body' => $body, 'idem' => $idem], JSON_UNESCAPED_SLASHES);
            file_put_contents($this->outbox, $line . "\n", FILE_APPEND | LOCK_EX);
            return null;
        }
        $this->flushOffline();
        return $res;
    }

    private function allowed(string $purpose): bool
    {
        return isset($this->consent[$purpose === '' ? self::DEFAULT_PURPOSE : $purpose]);
    }

    /** Proto-JSON event.v1.Envelope. The anonymous id is sent only when there is one: with accountId alone the edge stores the event under the account. */
    private function envelope(string $id, string $name, array $props, array $subject, string $purpose, array $ids = [], ?string $traceparent = null, ?string $occurredAt = null): array
    {
        $purpose = $purpose === '' ? self::DEFAULT_PURPOSE : $purpose;
        $acct = (string) ($subject['accountId'] ?? '');
        $wire = [];
        if (((string) ($subject['anonymousId'] ?? '')) !== '') {
            $wire['propertyIdScoped'] = (string) $subject['anonymousId'];
        }
        if ($acct !== '') {
            $wire['accountId'] = $acct;
        }
        if ($ids) {
            $wire['identifiers'] = $ids;
        }
        // a valid traceparent per event, else the request's; an invalid one is never sent (DX-107)
        $trace = self::validTraceparent($traceparent) ?? $this->traceparent;
        return [
            'eventId' => $id, 'eventName' => $name, 'schemaVersion' => 1,
            'occurredAt' => $occurredAt ?? (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'subject' => $wire ?: new \stdClass, 'purposes' => [self::PURPOSES[$purpose] ?? $purpose],
            'attributes' => (object) $props, // {} not [] when empty
            'provenance' => ['sdk' => 'bivrotha-php', 'sdkVersion' => self::VERSION],
        ] + ($trace !== null ? ['traceparent' => $trace] : []);
    }

    private function send(string $method, string $path, ?array $body = null, ?string $idem = null): ?array
    {
        // [] is an empty object on the wire, not an array
        $payload = $body === null ? null : ($body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        for ($attempt = 0; ; $attempt++) {
            $last = $attempt >= $this->maxRetries;
            $wait = 0.0;
            $h = $this->authHeaders();
            if ($payload !== null) {
                $h['content-type'] = 'application/json';
            }
            if ($idem !== null) {
                $h['idempotency-key'] = $idem;
            }
            $res = $this->http($method, preg_match('#^https?://#', $path) ? $path : $this->baseUrl . $path, $payload, $h);
            [$status, $raw] = $res;
            if ($status === 0) { // transport error
                if ($last) {
                    throw new \RuntimeException("bivrotha: {$method} {$path}: {$raw}");
                }
            } elseif ($status < 300) {
                return $raw === '' || $status === 204 ? null : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } else {
                $err = BivrothaException::fromResponse($status, $raw, $res[3] ?? null);
                if (!$err->retryable() || $last) {
                    throw $err;
                }
                $wait = (float) $err->retryAfter;
            }
            ($this->sleep)(max($wait, mt_rand() / mt_getrandmax() * min(5.0, 0.1 * 2 ** $attempt)));
        }
    }

    /** @return array{int,string,string,?string} status (0 on transport error), body, ETag and Retry-After */
    protected function http(string $method, string $url, ?string $payload, array $headers): array
    {
        $lines = ['connection: close'];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => $lines, 'content' => $payload ?? '',
            'timeout' => $this->timeout + $this->extraTimeout, 'ignore_errors' => true, 'follow_location' => 0, 'protocol_version' => 1.1,
        ]]);
        $fp = @fopen($url, 'rb', false, $ctx);
        if ($fp === false) {
            return [0, error_get_last()['message'] ?? 'request failed', ''];
        }
        $resHeaders = stream_get_meta_data($fp)['wrapper_data'] ?? [];
        $raw = (string) stream_get_contents($fp);
        fclose($fp);
        if (!preg_match('#^HTTP/\S+ (\d{3})#', (string) ($resHeaders[0] ?? ''), $m)) {
            return [0, 'malformed response', ''];
        }
        $etag = '';
        $retryAfter = null;
        foreach ($resHeaders as $line) {
            if (stripos((string) $line, 'etag:') === 0) {
                $etag = trim(substr((string) $line, 5));
            } elseif (stripos((string) $line, 'retry-after:') === 0) {
                $retryAfter = trim(substr((string) $line, 12));
            }
        }
        return [(int) $m[1], $raw, $etag, $retryAfter];
    }
}
