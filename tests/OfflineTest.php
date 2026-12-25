<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\Client;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

/** Client with the network replaced: records calls, can be taken offline. */
final class OfflineStubClient extends Client
{
    public array $calls = [];
    public bool $down = false;

    protected function http(string $method, string $url, ?string $payload, array $headers): array
    {
        $this->calls[] = [$method, $url, $payload === null ? null : json_decode($payload, true)];
        if ($this->down) {
            return [0, 'down', ''];
        }
        if (str_ends_with($url, '/api/oauth/token')) {
            return [200, '{"access_token":"jwt","expires_in":3600}', ''];
        }
        return [200, '{"revoked":["collection_stopped"]}', ''];
    }
}

final class OfflineTest extends TestCase
{
    public function testRevokeOfflineOutboxAndTokenUrl(): void
    {
        $dir = sys_get_temp_dir() . '/bvr-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $c = new OfflineStubClient('https://e', apiKey: 's', maxRetries: 0, sleep: static fn () => null, offlineDir: $dir);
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
        $o = new OfflineStubClient('https://edge.invalid', clientId: 'i', clientSecret: 's');
        $this->assertSame('jwt', $o->token());
        $this->assertSame('https://app.bivrotha.com/api/oauth/token', $o->calls[0][1]);
    }
}
