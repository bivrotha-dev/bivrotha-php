# Bivrotha PHP SDK

Server-side PHP client for Bivrotha: consent-gated events, identify with contact tokenisation, and profile reads. PHP 8.1+, no runtime dependencies, no global state.

## Install

Not on Packagist yet. Add the mirror as a repository:

```json
{
  "repositories": [{ "type": "vcs", "url": "https://github.com/bivrotha-dev/bivrotha-php" }],
  "require": { "bivrotha/bivrotha": "dev-main" }
}
```

Without Composer (for example in a WordPress plugin), copy `src/` and `require_once __DIR__ . '/bivrotha/src/bivrotha.php';`.

## Usage

```php
$bv = new Bivrotha\Client('https://edge.bivrotha.com', apiKey: getenv('BV_SECRET'), propertyId: getenv('BV_PROPERTY'));

$bv->setConsent(['analytics']); // nothing is sent until consent is set
$bv->track('purchase', ['total' => 42], ['accountId' => 'u_1']);
$bv->identify('u_1', contact: ['email' => 'a@b.com']);
$bv->batch([['event' => 'view', 'purpose' => 'analytics'], ['event' => 'ad_click', 'purpose' => 'advertising']]); // 1
$features = $bv->features('u_1', ['intent'], 'personalization');
```

Failures throw `Bivrotha\BivrothaException` with `->status`, `->errorCode`, `->fields`, `->requestId`, `->docs` and
`->retryAfter` (seconds, from Retry-After; a 429 `erase_rate_limited` is thrown at once) and `->retryable()`.

Errors follow the API shape `{error, message, fields:[{path, rule}], requestId, docs}`; 429 and 5xx are
retried (3 times, jittered backoff, same idempotency key) before the error is raised.

## API

| Method                                                                                             | Edge route                            | Notes                                                                                                                                                                              |
| -------------------------------------------------------------------------------------------------- | ------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `new Client(baseUrl:, apiKey:, propertyId:)`                                                       |                                       | `propertyId` set: `apiKey` is the property secret, sent as `X-Bivrotha-Property` / `X-Bivrotha-Secret`; or `clientId:` + `clientSecret:` for OAuth                                 |
| `setConsent(array $purposes)`                                                                      |                                       | Granted purposes; nothing is sent before this                                                                                                                                      |
| `track($event, $props, $subject, $purpose)`                                                        | `POST /v1/events`                     | `true` if sent                                                                                                                                                                     |
| `batch(array $events, $defaults, $atomic)`                                                         | `POST /v1/batch`                      | Returns the number sent; `$defaults` (context, consentRef, sentAt, ...) are sent once as `defaults` (EV-20); `$atomic` = `?atomic=1`                                               |
| `batchReceipts(...)`, `importEvents($events, $effects, $defaults, $atomic)`                        | `POST /v1/batch`, `POST /v1/import`   | `Receipts`: `replayed`, `payloadMismatches`, `duplicates()` (`duplicateOf`, `payloadMatches`, `firstReceivedAt`); import sends 1000 rows per request                               |
| `waitProcessed($event, $props, $subject, $purpose, $timeoutMs)`                                    | `POST /v1/events?wait=processed`      | Sends now; `Receipts` with `fate()`, `reached`, `waitedMs`, `skipped` (EV-19)                                                                                                      |
| `alias(...)`, `aliasBatch($pairs, $dryRun)`                                                        | `POST /v1/alias`, `/v1/alias/batch`   | Need `personalization` consent (else `null`, nothing sent); batch sends 1000 pairs per request and numbers rows over the whole list                                                |
| `track(..., $traceparent)`, `setTraceparent($header)`                                              |                                       | W3C trace context (DX-107): a valid traceparent is sent as the event's `traceparent`, an invalid one never; `setTraceparent($_SERVER['HTTP_TRACEPARENT'] ?? null)` for the request |
| `Client::eventIdFrom($namespace, ...$parts)`                                                       |                                       | Deterministic UUIDv5 event id (EV-18), same in every SDK                                                                                                                           |
| `identify($accountId, $anonymousId, $contact, $traits, $purpose)`                                  | `POST /v1/identify`                   | Email and phone are normalised; the edge tokenises them                                                                                                                            |
| `features($subject, $patterns, $purpose)`                                                          | `GET /v1/profiles/{subject}/features` |                                                                                                                                                                                    |
| `recommend($slot, $catalog, $subject, $limit, $purpose, $extra)`                                   | `POST /v1/recommend`                  | The one recommend body; `$extra` carries `strategy`, `itemId`, `candidateIds`, `filters`, `rules`, ...                                                                             |
| `flag($key, $subject, $segments, $traits, $fallback)`, `flagValue`, `flagDecision`, `refreshFlags` | `GET /v1/flags`                       | Local evaluation (ruleset v2), re-read every `flagsTtl` (30 s) with the ETag; needs the `personalization` purpose                                                                  |
| `revoke($subject, $purposes, $erase)`                                                              | `POST /v1/consent/revoke`             | Withdraws purposes (all when `null`); `$erase` also deletes raw events                                                                                                             |
| `consentGet($subject)`                                                                             | `GET /v1/consent/{subject}`           | Stored consent of the person (all linked ids): `purposes`, `denied`, `answers`, `receipts`                                                                                         |
| `flushOffline()`                                                                                   |                                       | With `offlineDir:`, sends that fail transiently wait in an outbox and replay in order                                                                                              |
| `tokenUrl:`                                                                                        |                                       | Client-credentials endpoint, default `https://app.bivrotha.com/api/oauth/token`                                                                                                    |
| `Client::normalizeContact`, `Client::uuid7`                                                        |                                       | Helpers                                                                                                                                                                            |

`BivrothaException` has `retryable()` and `readonly int $retryAfter` (the `Retry-After` header, else the body's `retryAfter`, else 0); the retry loop waits at least that long, and a 429 `erase_rate_limited` is never retried.

Typed subclasses of `BivrothaException`: `Bivrotha\PlanUpgradeRequired` (402; `->requiredPlan`, `->feature`),
`Bivrotha\QuotaExceeded` (429 quota_exceeded, never retried; `->meter`, `->scope`, `->limit`, `->used`, `->resetsAt`, `->upgradeUrl`) and `Bivrotha\InvalidCursor` (`->errorCode === 'invalid_cursor'`). A 403 keeps the server's code, e.g. `server_only`.

## Signed envelopes

```php
$results = \Bivrotha\Envelopes::sendEnvelopes($ingestUrl, $sourceSecret, [[
    'id' => 'e1', 'type' => 'acme.form.submitted', 'occurred_at' => '2026-12-19T10:00:00Z', 'person' => ['id' => 'acc_1'],
]]);
```

Sends 1 to 100 envelopes (`Envelopes::MAX_BATCH`) to a connector source (the `ingestUrl` of `POST /integrations`), signed with its secret in `X-Bivrotha-Signature`. A batch is not atomic: read the per-item results (`status` accepted, ignored or invalid), one per envelope in request order. A refused request throws `BivrothaException`. `Webhook::sign` and `Webhook::verify($secret, $rawBody, $header)` sign and check the same header (any `v1` may match while a secret is rotated).

## Management API

Calls `/api/v1` on the host your `tokenUrl:` points at.

```php
$client->aspects()->list(search: 'age', domain: 'demographics', limit: 50);   // items, total, nextCursor
foreach ($client->aspects()->all(domain: 'demographics') as $a) {             // pages lazily
    echo $a['key'], "\n";
}
$client->aspects()->get('demographics.age_band', 2);                          // + relations, graph
$client->aspects()->domains();
$client->aspects()->setOverride('demographics.age_band', ['label' => 'Age group']);
$client->aspects()->clearOverride('demographics.age_band');

foreach ($client->paginate('/audiences', ['sort' => '-createdAt']) as $aud) {  // any management list
}
$client->billing()['devLookups'];                                             // used, limit
$client->installVocabulary('v1', merge: true);
$client->jobs()->wait($jobId);                                                 // also list, get, cancel
```

Every other management operation is a client method named for the Node call, for example
`$client->dsrExportLink($id, ['format' => 'ndjson'])`, `$client->logDrainsCreate([...])`, `$client->operatorAccessApprove($id)`,
`$client->limitsGet(['orgId' => $org])`. Path ids are arguments; the params array carries the query fields or the JSON body
(a list is comma-joined in a query) and the result is the decoded JSON. `aspectsAllChanges` and `profilesExport` return a
Generator over every page; `recommendBulkDownload($id)` returns the run's rows. The methods are generated
(`node ../go/gen/gen_mgmt.mjs`) from `../go/gen/mgmt_ops.json`; do not edit `src/AdminGen.php`.

## Compatibility and support

- Feature support across every SDK: [SDK support matrix](SUPPORT-MATRIX.md). Every SDK runs the one shared conformance file (`sdk/conformance.json`, `testdata/conformance.json` in this repo): consent gating, batching, retries, UUIDv7 ids, purposes.
- Versioning: semver. Before 1.0 a minor release may change the API and says so in `CHANGELOG.md`; see the [stability promise](STABILITY.md).
- This repository is a read-only mirror of the SDK in the Bivrotha monorepo. Open issues [here](https://github.com/bivrotha-dev/bivrotha-php/issues/new?template=sdk.yml); changes land upstream and sync automatically.
