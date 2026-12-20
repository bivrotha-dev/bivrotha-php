<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
use Bivrotha\Client;
use Bivrotha\SizeEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ManagementTest.php';

/** The alias, eventIdFrom, trace, ingest and errorModel sections of sdk/conformance.json, plus the receipts of a batch or import. */
final class IngestTest extends TestCase
{
    private static function section(string $name, ?callable $keep = null): array
    {
        $file = is_file(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        $out = [];
        foreach (json_decode((string) file_get_contents($file), true)[$name]['cases'] as $c) {
            if ($keep === null || $keep($c)) {
                $out[$c['name']] = [$c];
            }
        }
        return $out;
    }

    private static function client(array $exchanges, ?array $consent): ScriptedClient
    {
        $cl = new ScriptedClient(baseUrl: 'https://edge', apiKey: 'bvk_k', sleep: static fn () => null);
        $cl->exchanges = $exchanges;
        if ($consent !== null) {
            $cl->setConsent($consent);
        }
        return $cl;
    }

    public function testSetSizesSendsEntriesWithoutUnsetKeys(): void
    {
        $cl = self::client([['status' => 200, 'response' => []]], ['personalization']);
        self::assertTrue($cl->setSizes('u1', [
            new SizeEntry('shoes', '10.5', 'us', 'mens'),
            new SizeEntry('tops', 'M'),
        ]));
        self::assertSame('PUT', $cl->seen[0]['method']);
        self::assertSame(['values' => ['sizes' => [
            ['domain' => 'shoes', 'value' => '10.5', 'system' => 'us', 'scale' => 'mens'],
            ['domain' => 'tops', 'value' => 'M'],
        ]]], $cl->seen[0]['body']);
    }

    public static function aliasCases(): array
    {
        return self::section('alias');
    }

    public static function eventIdCases(): array
    {
        return self::section('eventIdFrom');
    }

    public static function traceCases(): array
    {
        return self::section('trace', static fn ($c) => !isset($c['sdks']) || in_array('php', $c['sdks'], true));
    }

    public static function ingestCases(): array
    {
        // the calls this SDK has: waitProcessed, batch (defaults, atomic) and importEvents
        return self::section('ingest', static fn ($c) => (!isset($c['sdks']) || in_array('php', $c['sdks'], true))
            && (isset($c['response']) && ($c['call']['options']['wait'] ?? '') === 'processed'
            || in_array($c['call']['op'], ['batch', 'import'], true)));
    }

    public static function errorCases(): array
    {
        return self::section('errorModel');
    }

    #[DataProvider('aliasCases')]
    public function testAlias(array $c): void
    {
        $cl = self::client(array_map(static fn ($x) => ['status' => $x['status'], 'response' => $x['response']], $c['exchanges']), $c['consent']);
        $call = $c['call'];
        try {
            $got = $call['op'] === 'alias'
                ? $cl->alias($call['anonymousId'], $call['accountId'])
                : $cl->aliasBatch($call['pairs'], $call['dryRun'] ?? false);
        } catch (BivrothaException $e) {
            self::assertSame([$c['error']['status'], $c['error']['code']], [$e->status, $e->errorCode]);
            self::assertSame($c['error']['details'], json_decode($e->body, true)['details']);
            return;
        }
        self::assertCount(count($c['exchanges']), $cl->seen);
        foreach ($c['exchanges'] as $i => $x) {
            self::assertSame($x['request']['path'], $cl->seen[$i]['path']);
            self::assertEquals($x['request']['body'], $cl->seen[$i]['body']);
        }
        self::assertEquals($c['result'], $got);
    }

    #[DataProvider('eventIdCases')]
    public function testEventIdFrom(array $c): void
    {
        self::assertSame($c['expected'], Client::eventIdFrom($c['namespace'], ...$c['parts']));
    }

    #[DataProvider('traceCases')]
    public function testTrace(array $c): void
    {
        $cl = self::client([['status' => 200, 'response' => []]], ['analytics']);
        if (isset($c['requestHeader'])) {
            $cl->setTraceparent($c['requestHeader']);
        }
        $cl->track('e', [], ['accountId' => 'u'], 'analytics', $c['traceparent']);
        $sent = $cl->seen[0]['body'];
        self::assertSame($c['expect']['traceparent'], $sent['traceparent'] ?? null);
        self::assertSame($c['expect']['traceparent'] === null, !array_key_exists('traceparent', $sent));
    }

    #[DataProvider('ingestCases')]
    public function testIngest(array $c): void
    {
        $cl = self::client([['status' => 202, 'response' => $c['response'] ?? []]], $c['consent']);
        $call = $c['call'];
        $got = match ($call['op']) {
            'track' => $cl->waitProcessed($call['event'], $call['props'], $call['subject'], $call['purpose'], $call['options']['timeoutMs'] ?? null),
            'batch' => $cl->batchReceipts($call['events'], $call['defaults'] ?? null, $call['atomic'] ?? false)[1],
            'import' => $cl->importEvents(array_map(static fn ($e) => $e + ['occurredAt' => '2025-01-01T00:00:00Z'], $call['events']), $call['effects'] ?? null),
        };
        $seen = $cl->seen[0];
        self::assertSame($c['request']['path'], $seen['path']);
        parse_str($c['request']['query'], $q);
        self::assertSame($q, $seen['query']);
        $first = $seen['body']['events'][0] ?? $seen['body'];
        foreach ($c['request']['subject'] ?? [] as $k => $v) {
            self::assertSame($v, $first['subject'][$k]);
        }
        if (isset($c['request']['defaults'])) {
            self::assertSame($c['request']['defaults'], $seen['body']['defaults']);
        }
        foreach ($c['result'] ?? [] as $k => $v) {
            self::assertEquals($v, $k === 'fate' ? $got->fate() : $got->$k);
        }
    }

    #[DataProvider('errorCases')]
    public function testErrorModel(array $c): void
    {
        $body = is_array($c['body']) ? json_encode($c['body']) : (string) $c['body'];
        $e = BivrothaException::fromResponse($c['status'], $body, $c['headers']['retry-after'] ?? null);
        $x = $c['expect'];
        isset($x['code']) && self::assertSame($x['code'], $e->errorCode);
        isset($x['retryable']) && self::assertSame($x['retryable'], $e->retryable());
        array_key_exists('retryAfter', $x) && self::assertSame($x['retryAfter'] ?? 0, $e->retryAfter);
    }

    public function testRetryAfterHeaderBeatsBodyAndEraseRateLimitedIsNeverRetried(): void
    {
        $e = BivrothaException::fromResponse(429, '{"error":"rate_limited","retryAfter":5}', '9');
        self::assertSame(9, $e->retryAfter);
        $erase = BivrothaException::fromResponse(429, '{"error":"erase_rate_limited","retryable":true}', '3');
        self::assertFalse($erase->retryable());
        self::assertSame(3, BivrothaException::fromResponse(402, '{"error":"plan_upgrade_required"}', '3')->retryAfter);
    }

    public function testBatchReceiptsCarryReplayedMismatchesAndDuplicateFields(): void
    {
        $cl = self::client([['status' => 202, 'response' => ['accepted' => 0, 'duplicate' => 1, 'replayed' => true, 'payloadMismatches' => 1,
            'events' => [['index' => 0, 'status' => 'duplicate', 'duplicateOf' => 'e1', 'payloadMatches' => false, 'firstReceivedAt' => '2025-01-01T00:00:00Z']]]]], ['analytics']);
        [$n, $r] = $cl->batchReceipts([['event' => 'a']]);
        self::assertSame(1, $n);
        self::assertTrue($r->replayed);
        self::assertSame(1, $r->payloadMismatches);
        self::assertSame('e1', $r->duplicates()[0]['duplicateOf']);
        self::assertFalse($r->duplicates()[0]['payloadMatches']);
    }

    public function testImportIdsAreStableAndChunksAreAdded(): void
    {
        $ev = ['event' => 'a', 'occurredAt' => '2025-01-01T00:00:00Z', 'subject' => ['accountId' => 'u'], 'props' => ['b' => 1, 'a' => 2]];
        $rows = array_fill(0, 1001, $ev);
        $cl = self::client([
            ['status' => 202, 'response' => ['duplicate' => 1000, 'replayed' => true, 'payloadMismatches' => 1]],
            ['status' => 202, 'response' => ['duplicate' => 1, 'replayed' => true]],
        ], ['analytics']);
        $r = $cl->importEvents($rows + [1001 => ['purpose' => 'ads'] + $ev], 'all');
        self::assertSame(['effects' => 'all'], $cl->seen[0]['query']);
        self::assertCount(1000, $cl->seen[0]['body']['events']);
        self::assertSame($cl->seen[0]['body']['events'][0]['eventId'], $cl->seen[1]['body']['events'][0]['eventId']);
        self::assertSame([1001, true, 1, 1], [$r->duplicate, $r->replayed, $r->payloadMismatches, $r->notSent]);
    }

    public function testAliasBatchChunksAndNumbersRowsOverTheWholeList(): void
    {
        $pairs = array_fill(0, 1001, ['anonymousId' => 's', 'accountId' => 'u']);
        $cl = self::client([
            ['status' => 200, 'response' => ['results' => [['index' => 0, 'status' => 'linked']], 'counts' => ['linked' => 1]]],
            ['status' => 200, 'response' => ['results' => [['index' => 0, 'status' => 'noop']], 'counts' => ['noop' => 1]]],
        ], ['personalization']);
        $r = $cl->aliasBatch($pairs);
        self::assertCount(1000, $cl->seen[0]['body']['pairs']);
        self::assertSame([0, 1000], array_column($r['results'], 'index'));
        self::assertSame([1, 1], [$r['counts']['linked'], $r['counts']['noop']]);
    }

    public function testBatchDefaultsAndAtomic(): void
    {
        $cl = self::client([['status' => 202, 'response' => []]], ['analytics']);
        $cl->batch([['event' => 'a']], ['consentRef' => 'c1'], true);
        self::assertSame(['atomic' => '1'], $cl->seen[0]['query']);
        self::assertSame(['consentRef' => 'c1'], $cl->seen[0]['body']['defaults']);
    }
}
