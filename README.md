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

## Compatibility and support

- Feature support across every SDK: [SDK support matrix](SUPPORT-MATRIX.md). Every mobile SDK passes the same conformance suite (`mobile-conformance.json`: consent gating, batching, retries, UUIDv7 ids, purposes); every server SDK passes `conformance.json`.
- Versioning: semver. Before 1.0 a minor release may change the API and says so in `CHANGELOG.md`; see the [stability promise](STABILITY.md).
- This repository is a read-only mirror of the SDK in the Bivrotha monorepo. Open issues here; changes land upstream and sync automatically.
