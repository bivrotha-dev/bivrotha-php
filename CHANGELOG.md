# Changelog

All notable changes to this SDK. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [semver](https://semver.org/) (see STABILITY.md).

## [Unreleased]

### Removed

- **Breaking:** flags and experiments: `flag`, `flagValue`, `flagDecision`, `refreshFlags`, `Bivrotha\Flags` and the `flagsTtl` constructor argument.

### Migration

- Feature flags and experiments are no longer part of Bivrotha; use a flag service such as Lucida or any OpenFeature provider. Customers keep sending `$exposure` through `track` if they want it in Bivrotha.

## [0.5.0] - 2026-12-22

The deprecation-notice period and the release-candidate week were waived for this pre-1.0 release; see Migration.

### Added

- Identifier helpers (shared vectors, `identifierHelpers`): `Bivrotha\Identifiers`: `normalizeEmail`, `normalizePhone`, `hashIdentifier`, `scrubPii`.
- `Envelopes::sendEnvelopes($ingestUrl, $secret, $envelopes, $now)` (IN-41, IN-P22): sends 1 to `Envelopes::MAX_BATCH` (100) signed envelopes to a connector source and returns one result array per envelope in order; a single envelope the consent lane did not keep has `lane` `anonymous`. With `Webhook::sign($secret, $body, $t)` and `Webhook::verify($secret, $body, $header, $tolerance, $now)` (constant-time, any `v1` may match during a secret rotation).
- Management methods for the rest of the ops the shared conformance file names: region moves (`regionMovesPlan`, `regionMovesCancel`), sandbox seed and clear, network agreement and reports, market licenses, ledger and statements, billing profile, portal, plan change, estimate and usage export, org get and update, `propertiesPromote`, interest settings and aspect coverage. `environment` (`dev` or `staging`) now also picks the data space of management calls, sent as `?environment=` (OP-12).
- Flag rules: the `known` and `unknown` condition operators (MK-20) match like `exists` and `not_exists`; the shared vectors pin them.

- Exposure epoch (AJ-83): a flag's `epoch` (raised each time an experiment on it starts or resumes) is part of the exposure memory's key, so a new epoch sends each `$exposure` again.
- `SizeEntry` and `setSizes($subject, $sizes)` write the `sizes` preference (PF-72, PF-P40): an entry per garment domain and sizing system; null `system`, `scale`, `width` and `length` are left out.
- `catalogChanges($catalog, $kind, $after, $limit)` (`GET /v1/catalogs/changes`), `catalogImport($url, $options)`, `catalogDelete($ids, $catalog, $reason)` and `$effects` on `catalogUpsert` (`profile_only` or `none` for a history load; `all` sends nothing); reason `sold` logs a delete as a sale (MK-44).
- Every management operation of the shared conformance file as a client method (about 100: `dsr*`, `rights*`, `limits*`, `logDrains*`, `properties*`, `propertyGroups*`, `operatorAccess*`, `connectors*`, `interests*`, `requests*`, `members*`, `recommendBulk*`, `profilesExport`, `profilesAt`, ...), generated from `sdk/go/gen/mgmt_ops.json`; `recommendBulkDownload`, `installVocabulary(pack:)`, `aspects()->list(type:, origin:)`, `aspects()->get(types:, minWeight:)`, `lookalikeScore(explain:)`.
- `Bivrotha\QuotaExceeded` (a `BivrothaException`): a 429 `quota_exceeded` is never retried, even by an older server, and exposes `meter`, `scope`, `limit`, `used`, `resetsAt`, `upgradeUrl` (OP-45).
- `$client->jobs()` (`list`, `get`, `cancel`, `wait`): management jobs; `wait` throws `job_wait_timeout`.
- `consentGet($subject)`: stored consent of the person the subject belongs to.
- `getTombstone` and `liftTombstone($subject, $reason)`.
- `BivrothaException::$retryAfter` (seconds, `readonly`): the `Retry-After` header beats the body's `retryAfter`; a 429 `erase_rate_limited` is thrown at once, not retried.
- `aliasBatch($pairs, $dryRun)` (`POST /v1/alias/batch`): 1000 pairs per request, per-pair status, `observedAt`, `dryRun`.
- `Client::eventIdFrom($namespace, ...$parts)`: deterministic UUIDv5 event ids (EV-18).
- `Receipts` (from `batchReceipts`, `importEvents`, `waitProcessed`): `replayed`, `payloadMismatches`, `duplicates()` (`duplicateOf`, `payloadMatches`, `firstReceivedAt`); `importEvents` (`POST /v1/import`).
- `waitProcessed(...)`: `POST /v1/events?wait=processed` with a timeout, returns the event's fate.
- `batch($events, $defaults, $atomic)`: `$defaults` are sent once as the body's `defaults`; `$atomic` adds `?atomic=1`.
- W3C trace context (DX-107): `track(..., $traceparent)`, `setTraceparent()`, `Client::validTraceparent()`; an invalid value is never sent.

### Changed

- `alias()` now defaults to the `personalization` purpose (was `analytics`) and sends nothing, returning `null`, without it.
- Warns once when the `apiKey` does not start with `bvk_` (`expected a bvk_ secret key`). The key is never printed.

### Fixed

- A subject with only an `accountId` is sent as `{accountId}`; no event id stands in for an anonymous id.

### Migration

- `alias()` needs the personalization purpose now (it was analytics): grant it, or pass the purpose explicitly.
- A new one-time warning appears if the API key does not start with `bvk_`; use a secret key to silence it.

## [0.4.1] - 2026-12-19

### Added

- `org` constructor option (default `BIVROTHA_ORG`) sent as `?orgId` on management calls.

## [0.4.0] - 2026-12-18

### Added

- Aspects: `$client->aspects()->list/all/get/domains/setOverride/clearOverride` (`/api/v1/aspects`).
- `paginate($path, $query)`: a `Generator` over every item of any management list, following
  `nextCursor` lazily and keeping the sort.
- `billing()` (with `devLookups ['used', 'limit']`) and `installVocabulary($version = 'v1', $merge = false)`.
- Typed errors extending `BivrothaException` (no longer `final`): `PlanUpgradeRequired` (402,
  `requiredPlan`, `feature`) and `InvalidCursor` (`errorCode === 'invalid_cursor'`), built by
  `BivrothaException::fromResponse`. A 403 keeps its code (`server_only`, `forbidden`), lookalike calls included.
- Lookalikes: `lookalike(context, options)` (`POST /v1/lookalike`) and `lookalikeScore(seed)`
  (`POST /v1/lookalike/score`). Answers are aggregates over at least 50 neighbours; see
  docs/lookalikes.md. Scoring a known user (`accountId`/`userId`) needs a server secret key.

## [0.3.0] - 2026-12-18

### Added

- `new Client()` reads `BIVROTHA_EDGE_URL`, `BIVROTHA_API_KEY` and `BIVROTHA_PROPERTY_ID`
  when unset (`NET_*` still work); `Client::envDefault($name)`.
- `profile` (include, keys, explain), `get/set/clearPreferences`, `alias` (merge result),
  `eventFate`, `recentEvents`, `changes` and `changeStream` (SSE, `names: legacy`).
- `features` sends `keys=`; routes come from the generated `Routes` class.
- Local flag evaluation (`flag`, `flagValue`, `flagDecision`, `refreshFlags`, `Flags`; ruleset v2, ETag re-reads), `revoke`, an offline outbox (`offlineDir`, `flushOffline`).
- `BivrothaException` parses the API error shape: `errorCode`, `fields`, `requestId`, `docs`, `retryable()`.
- README documents every method, its edge route, retries and errors; links to the SDK support matrix and stability promise.
- Release workflow publishes to the registry when enabled (see the monorepo `docs/runbooks/sdk-releasing.md`).

### Fixed

- Client credentials go to `tokenUrl` (default `https://app.bivrotha.com/api/oauth/token`), not the edge.

## [0.1.0]

First release.
