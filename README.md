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

Failures throw `Bivrotha\BivrothaException` with `->status`.

## API

| Method | Does |
|---|---|
| `new Client($baseUrl, apiKey:, propertyId:, clientId:, clientSecret:)` | Client |
| `setConsent(array $purposes)` | Granted purposes |
| `track($event, $props, $subject, $purpose)` | `true` if sent |
| `batch(array $events)` | Number sent |
| `identify($accountId, $anonymousId, $contact, ...)` | Links ids, tokenises contacts |
| `features($subject, $patterns, $purpose)` | Profile features |
| `recommend($slot, $catalog, ...)` | See known issues |

## Rules that apply to every call

- **Authenticate with the property id plus the `bvk_` secret.** They are sent as `X-Bivrotha-Property` and `X-Bivrotha-Secret`. An API key without a property id goes out as a bearer token, which the edge refuses for `bvk_` keys. The client-credentials (OAuth) option posts to the edge in 0.1.x, which does not serve the token endpoint; mint tokens at `https://app.bivrotha.com/api/oauth/token` yourself if you need them.
- **Set the base URL** to `https://edge.bivrotha.com`. There is no default.
- **Consent fails closed.** Nothing is sent until you set the purposes the person granted. A call for a purpose not granted returns false (or 0) and sends nothing. The default purpose is `analytics`; short (`advertising`) and long (`PURPOSE_ADVERTISING`) forms both work.
- **The server must also see consent.** The engine processes an event only when the person has a stored consent receipt and your organization's member policy permits the purpose ([purposes](https://bivrotha.com/docs/concepts/purposes)).
- **Retries**: 429 and 5xx are retried with jittered exponential backoff and the same `Idempotency-Key`. Other failures raise an error carrying the HTTP status and body.
- **Event ids** are generated as UUIDv7.
- **Contacts** (email, phone) are normalised and sent raw over TLS from your server; the engine tokenises them. Never hash them yourself.

## Known issues in 0.1.x

- `recommend` sends `{subject, slot, catalog}`; the edge wants `{subjectId, purpose, candidateIds, seenIds, limit}` and returns `400 bad_request`. Call `POST /v1/recommend` directly ([body](https://bivrotha.com/docs/reference/edge)).
- `features` sends `names=` (the edge reads `keys=`, so you get every feature; filter yourself) and passes the purpose through unchanged. Pass the **short** purpose, for example `personalization`; the long form returns `502`.

See [known issue K4](https://bivrotha.com/docs/known-issues#k4).

## Documentation

- [Quickstart](https://bivrotha.com/docs/quickstart)
- [Purposes and consent](https://bivrotha.com/docs/concepts/purposes)
- [Edge API reference](https://bivrotha.com/docs/reference/edge)
- [SDK matrix](https://bivrotha.com/docs/sdks)
- [Known issues](https://bivrotha.com/docs/known-issues)
- Changelog: https://bivrotha.com/docs/changelog

## License

Apache-2.0.

This repository is a read-only mirror of the package in the Bivrotha monorepo. Open issues here; changes land upstream and sync automatically.
