# Bivrotha PHP SDK

Server-side PHP client for sending consent-gated events to Bivrotha.

## Install

```
composer require bivrotha/bivrotha
```

PHP 8.1+, no runtime dependencies. Without Composer (for example in a WordPress plugin), copy `src/` and:

```php
require_once __DIR__ . '/bivrotha/src/bivrotha.php';
```

## Usage

```php
$bv = new Bivrotha\Client('https://edge.example.com', apiKey: getenv('BIVROTHA_API_KEY'));
// or: clientId:/clientSecret: (OAuth client credentials), or propertyId: with a property secret as apiKey

$bv->setConsent(['analytics']); // nothing is sent until consent is set
$bv->track('purchase', ['total' => 42], ['accountId' => 'u_1']);
$bv->identify('u_1', contact: ['email' => 'a@b.com']);
$bv->batch([['event' => 'view', 'purpose' => 'analytics'], ['event' => 'ad_click', 'purpose' => 'advertising']]); // 1
```

Only events whose purpose was granted leave the process. Failed requests are retried on 429/5xx with the same idempotency key; other failures throw `Bivrotha\BivrothaException` (with `->status`). The client holds no global state.

Docs: https://bivrotha.com/docs

## Compatibility and support

- Feature support across every SDK: [SDK support matrix](SUPPORT-MATRIX.md). Every mobile SDK passes the same conformance suite (`mobile-conformance.json`: consent gating, batching, retries, UUIDv7 ids, purposes); every server SDK passes `conformance.json`.
- Versioning: semver. Before 1.0 a minor release may change the API and says so in `CHANGELOG.md`; see the [stability promise](STABILITY.md).
- This repository is a read-only mirror of the SDK in the Bivrotha monorepo. Open issues here; changes land upstream and sync automatically.
