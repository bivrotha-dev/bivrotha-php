<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
use Bivrotha\Client;
use Bivrotha\PlanUpgradeRequired;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';
require_once __DIR__ . '/MgmtOps.php';

/** Client whose transport answers scripted exchanges and records what was asked. */
final class ScriptedClient extends Client
{
    public array $exchanges = [];
    public array $seen = [];

    protected function http(string $method, string $url, ?string $payload, array $headers): array
    {
        $u = parse_url($url);
        $q = []; // flat, like the other runners: `filter[status]` stays one key
        foreach (array_filter(explode('&', $u['query'] ?? '')) as $kv) {
            [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
            $q[urldecode($k)] = urldecode($v);
        }
        $this->seen[] = ['method' => $method, 'host' => $u['host'], 'path' => $u['path'], 'query' => $q,
            'body' => $payload === null ? null : json_decode($payload, true)];
        $x = array_shift($this->exchanges);
        return [$x['status'], $x['response'] === null ? '' : json_encode($x['response']), '', $x['headers']['retry-after'] ?? null];
    }
}

/** The management section of sdk/conformance.json. */
final class ManagementTest extends TestCase
{
    public function testOrgIsSentFirst(): void
    {
        $cl = new ScriptedClient('http://edge.test', apiKey: 'k', tokenUrl: 'http://app.test/api/oauth/token', org: 'o1');
        $cl->exchanges = [['status' => 200, 'response' => []]];
        $cl->refunds('e1');
        $this->assertSame(['orgId' => 'o1', 'eventId' => 'e1'], $cl->seen[0]['query']);
    }

    public function testCatalogChangesEffectsAndReason(): void
    {
        $cl = new ScriptedClient('http://edge.test', apiKey: 'k', tokenUrl: 'http://app.test/api/oauth/token');
        $cl->exchanges = array_fill(0, 6, ['status' => 200, 'response' => ['deleted' => 1]]);
        $cl->catalogChanges();
        $cl->catalogChanges('shop', 'price_dropped', 3, 50);
        $cl->catalogUpsert([['id' => 'a']], 'shop', 'upsert', 'all');
        $cl->catalogUpsert([['id' => 'a']], 'shop', 'upsert', 'profile_only');
        $cl->catalogImport('https://f/x', ['effects' => 'none']);
        $cl->catalogDelete(['a'], 'shop', 'sold');
        $this->assertSame([], $cl->seen[0]['query']);
        $this->assertSame(['catalog' => 'shop', 'kind' => 'price_dropped', 'after' => '3', 'limit' => '50'], $cl->seen[1]['query']);
        $this->assertArrayNotHasKey('effects', $cl->seen[2]['body']);
        $this->assertSame('profile_only', $cl->seen[3]['body']['effects']);
        $this->assertSame(['url' => 'https://f/x', 'effects' => 'none'], $cl->seen[4]['body']);
        $this->assertSame('sold', $cl->seen[5]['body']['reason']);
    }

    public function testJobsWaitTimesOutWithJobWaitTimeout(): void
    {
        $cl = new ScriptedClient(baseUrl: 'https://edge', apiKey: 'k', sleep: static fn (float $s) => usleep((int) ($s * 1e6)), tokenUrl: 'https://app/api/oauth/token');
        $cl->exchanges = array_fill(0, 200, ['status' => 200, 'response' => ['id' => 'j1', 'status' => 'running']]);
        try {
            $cl->jobs()->wait('j1', timeoutMs: 5, intervalMs: 1);
            self::fail('expected job_wait_timeout');
        } catch (BivrothaException $e) {
            self::assertSame([0, 'job_wait_timeout'], [$e->status, $e->errorCode]);
        }
    }

    public static function cases(): array
    {
        $file = file_exists(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        $out = [];
        $doc = json_decode((string) file_get_contents($file), true);
        // catalog: only the MK-44 cases (changes, effects); the rest of the section is node-only so far
        $catalog = array_filter($doc['catalog']['cases'], static fn ($c) => preg_match('/^(changes |upsert sends effects|upsert leaves effects|import posts effects)/', $c['name']));
        foreach (array_merge($doc['management']['cases'], $doc['jobs']['cases'], $catalog) as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    private static function call(Client $cl, array $call): mixed
    {
        $pick = static fn (string ...$ks) => array_intersect_key($call, array_flip($ks));
        $a = $cl->aspects();
        return match ($call['op']) {
            'aspects.list' => $a->list(...$pick('search', 'domain', 'sensitivity', 'limit', 'cursor', 'type', 'origin')),
            'aspects.all' => iterator_to_array($a->all(...$pick('search', 'domain', 'sensitivity', 'limit')), false),
            'aspects.get' => $a->get($call['key'], $call['depth'] ?? null, $call['types'] ?? null, $call['minWeight'] ?? null),
            'aspects.setOverride' => $a->setOverride($call['key'], $call['override']),
            'aspects.clearOverride' => $a->clearOverride($call['key']),
            'paginate' => iterator_to_array($cl->paginate($call['path'], $call['query']), false),
            'billing' => $cl->billing(),
            'tombstone.get' => $cl->getTombstone($call['subject']),
            'tombstone.lift' => $cl->liftTombstone($call['subject'], $call['reason']),
            'catalog.changes' => $cl->catalogChanges($call['catalog'] ?? null, $call['kind'] ?? null, $call['after'] ?? null, $call['limit'] ?? null),
            'catalog.upsert' => $cl->catalogUpsert($call['items'], $call['catalog'] ?? 'default', $call['mode'] ?? 'upsert', $call['effects'] ?? null),
            'catalog.import' => $cl->catalogImport($call['url'], array_diff_key($call, ['op' => 1, 'url' => 1])),
            'catalog.delete' => $cl->catalogDelete($call['ids'], $call['catalog'] ?? 'default', $call['reason'] ?? null),
            'jobs.list' => $cl->jobs()->list(...$pick('kind', 'status', 'limit', 'cursor')),
            'jobs.get' => $cl->jobs()->get($call['id']),
            'jobs.cancel' => $cl->jobs()->cancel($call['id']),
            'jobs.wait' => $cl->jobs()->wait($call['id'], intervalMs: $call['intervalMs'] ?? 2000),
            'vocabulary.install' => $cl->installVocabulary($call['version'] ?? 'v1', $call['merge'] ?? false, $call['pack'] ?? null),
            'members.tokens' => (static function () use ($cl, $call) { // list, then end one token when the case names it
                $out = $cl->membersTokens($call['userId'], ['orgId' => $call['orgId']]);
                return isset($call['revoke']) ? $cl->membersRevokeToken($call['userId'], $call['revoke'], ['orgId' => $call['orgId']]) : $out;
            })(),
            'recommend.bulk.download' => $cl->recommendBulkDownload($call['id']),
            default => MgmtOps::has($call['op']) ? MgmtOps::call($cl, $call) : throw new \LogicException("no PHP client method for op {$call['op']}"), // fail, never skip
        };
    }

    /** Every field of $want is in $got (extra response fields are fine). */
    private static function within(mixed $want, mixed $got): bool
    {
        if (is_array($want)) {
            if (!is_array($got) || (array_is_list($want) && count($want) !== count($got))) {
                return false;
            }
            foreach ($want as $k => $v) {
                if (!array_key_exists($k, $got) ? $v !== null : !self::within($v, $got[$k])) {
                    return false;
                }
            }
            return true;
        }
        return $want == $got;
    }

    #[DataProvider('cases')]
    public function testConformance(array $c): void
    {
        // OP-12: a case may build the client with the data-space environment, sent next to the org
        $env = $c['call']['adminEnvironment'] ?? null;
        $cl = new ScriptedClient(baseUrl: 'https://edge', apiKey: 'k', sleep: static fn () => null, tokenUrl: 'https://app/api/oauth/token',
            environment: $env, org: $env === null ? null : $c['call']['orgId']);
        $cl->exchanges = $c['exchanges'];
        if (isset($c['error'])) {
            try {
                self::call($cl, $c['call']);
                self::fail('expected an error');
            } catch (BivrothaException $e) {
                self::assertSame([$c['error']['status'], $c['error']['code']], [$e->status, $e->errorCode]);
                if (isset($c['error']['requiredPlan'])) {
                    self::assertInstanceOf(PlanUpgradeRequired::class, $e);
                    self::assertSame([$c['error']['requiredPlan'], $c['error']['feature']], [$e->requiredPlan, $e->feature]);
                }
            }
        } else {
            $got = self::call($cl, $c['call']);
            self::assertTrue(self::within($c['result'], $got), 'result ' . json_encode($got) . ', want ' . json_encode($c['result']));
        }
        self::assertSame([], $cl->exchanges);
        foreach ($c['exchanges'] as $i => $x) {
            $r = $x['request'];
            self::assertSame([$r['method'], 'app', $r['path']], [$cl->seen[$i]['method'], $cl->seen[$i]['host'], $cl->seen[$i]['path']]);
            self::assertEquals($r['query'] ?? [], $cl->seen[$i]['query']);
            if (array_key_exists('body', $r)) {
                self::assertEquals($r['body'], $cl->seen[$i]['body']);
            }
        }
    }
}
