<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\Client;
use Bivrotha\Flags;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

/** Client with the network replaced: records calls, can be taken offline. */
final class StubClient extends Client
{
    public array $calls = [];
    public bool $down = false;
    public array $doc = [];

    protected function http(string $method, string $url, ?string $payload, array $headers): array
    {
        $this->calls[] = [$method, $url, $payload === null ? null : json_decode($payload, true)];
        if ($this->down) {
            return [0, 'down', ''];
        }
        if (str_ends_with($url, '/v1/flags')) {
            return [200, json_encode($this->doc), '"e1"'];
        }
        if (str_ends_with($url, '/api/oauth/token')) {
            return [200, '{"access_token":"jwt","expires_in":3600}', ''];
        }
        return [200, '{"revoked":["collection_stopped"]}', ''];
    }
}

final class FlagsTest extends TestCase
{
    private static function vectors(): array
    {
        $p = __DIR__ . '/../testdata/flags-v2-vectors.json';
        return json_decode((string) file_get_contents(is_file($p) ? $p : __DIR__ . '/../../flags-v2-vectors.json'), true);
    }

    public function testSharedV2Vectors(): void
    {
        $v = self::vectors();
        foreach ($v['bucket'] as $b) {
            $this->assertSame($b['value'], sprintf('%.12f', Flags::bucket($b['salt'], $b['flag'], $b['subject'])));
        }
        $flags = array_column($v['flags'], null, 'key');
        foreach ($v['cases'] as $c) {
            $this->assertSame($c['expect'], Flags::evaluate($flags[$c['flag']], $c['ctx']), $c['name']);
        }
        $this->assertSame(1797501600000, Flags::parseRfc3339Ms('2026-12-17T10:00:00Z'));
        $this->assertNull(Flags::parseRfc3339Ms('2026-13-01T00:00:00Z'));
    }

    public function testClientFlagsStickyWithOneExposure(): void
    {
        $c = new StubClient('https://e', apiKey: 's', propertyId: 'p');
        $c->doc = ['environment' => 'prod', 'flags' => self::vectors()['flags']];
        $this->assertSame('control', $c->flag('checkout', 'acct-42'));
        $this->assertSame([], $c->calls);
        $c->setConsent(['analytics', 'personalization']);
        $v = $c->flag('checkout', 'acct-42');
        for ($i = 0; $i < 20; $i++) {
            $this->assertSame($v, $c->flag('checkout', 'acct-42'));
        }
        $gets = array_filter($c->calls, static fn ($x) => $x[0] === 'GET');
        $posts = array_filter($c->calls, static fn ($x) => $x[0] === 'POST');
        $this->assertCount(1, $gets);
        $this->assertCount(1, $posts);
        $this->assertSame('fb', $c->flag('missing', 'u1', fallback: 'fb'));
    }

    public function testARaisedEpochSendsTheExposureAgainAndTheSameEpochDoesNot(): void
    {
        $c = new StubClient('https://e', apiKey: 's', propertyId: 'p');
        $c->setConsent(['analytics', 'personalization']);
        $posts = static fn () => count(array_filter($c->calls, static fn ($x) => $x[0] === 'POST'));
        $serve = static function () use ($c): void {
            $c->flag('checkout', 'acct-42');
            $c->flag('checkout', 'acct-42');
        };
        $c->doc = ['environment' => 'prod', 'flags' => self::vectors()['flags']];
        $serve();
        $this->assertSame(1, $posts());
        $c->doc = ['environment' => 'prod', 'flags' => array_map(
            static fn ($f) => $f + ['epoch' => 1],
            self::vectors()['flags'],
        )];
        $c->refreshFlags();
        $serve();
        $this->assertSame(2, $posts());
        $c->refreshFlags();
        $serve();
        $this->assertSame(2, $posts());
    }

    public function testRevokeOfflineOutboxAndTokenUrl(): void
    {
        $dir = sys_get_temp_dir() . '/bvr-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $c = new StubClient('https://e', apiKey: 's', maxRetries: 0, sleep: static fn () => null, offlineDir: $dir);
        $c->setConsent(['analytics']);
        $c->down = true;
        $this->assertTrue($c->track('a'));
        $this->assertCount(1, file($dir . '/bivrotha-outbox.jsonl'));
        $c->down = false;
        $c->track('b');
        $this->assertSame(0, $c->flushOffline());
        $this->assertCount(3, $c->calls); // a (failed), b, a replayed
        $out = $c->revoke('u1', ['analytics'], true);
        $this->assertSame(['collection_stopped'], $out['revoked']);
        $this->assertSame(['subject' => 'u1', 'purposes' => ['PURPOSE_ANALYTICS'], 'erase' => true], end($c->calls)[2]);
        $o = new StubClient('https://edge.invalid', clientId: 'i', clientSecret: 's');
        $this->assertSame('jwt', $o->token());
        $this->assertSame('https://app.bivrotha.com/api/oauth/token', $o->calls[0][1]);
    }
}
