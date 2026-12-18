<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
use Bivrotha\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php'; // also proves the Composer-free loader works

/**
 * Runs the server section of sdk/conformance.json against a fake edge. PHP has no threads, so the edge is
 * `php -S` with tests/edge.php as router, recording requests into a temp dir.
 */
final class ConformanceTest extends TestCase
{
    private const V7 = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
    /** @var resource|null */
    private static $proc = null;
    private static string $state;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        self::$state = sys_get_temp_dir() . '/bv-edge-' . bin2hex(random_bytes(4));
        mkdir(self::$state);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $env = ['BV_STATE' => self::$state] + getenv();
        self::$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/edge.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', self::$port); $i++) {
            usleep(20000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$proc);
        proc_close(self::$proc);
        array_map('unlink', glob(self::$state . '/*'));
        rmdir(self::$state);
    }

    public static function cases(): iterable
    {
        $file = is_file(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        $live = getenv('BV_EDGE_URL') && getenv('BV_PROPERTY_ID') && getenv('BV_PROPERTY_SECRET');
        foreach (json_decode(file_get_contents($file), true)['server']['cases'] as $c) {
            yield $c['name'] . '/fake' => [$c, false];
            if ($live && ($c['live'] ?? false)) {
                yield $c['name'] . '/live' => [$c, true];
            }
        }
    }

    #[DataProvider('cases')]
    public function testConformance(array $c, bool $live): void
    {
        file_put_contents(self::$state . '/seen.jsonl', '');
        file_put_contents(self::$state . '/upstream.txt', $live ? getenv('BV_EDGE_URL') : '');
        file_put_contents(self::$state . '/responses.json', json_encode($c['responses']));
        $cl = new Client('http://127.0.0.1:' . self::$port, apiKey: $live ? getenv('BV_PROPERTY_SECRET') : 'k',
            propertyId: $live ? getenv('BV_PROPERTY_ID') : null, sleep: static fn () => null);
        if ($c['consent'] !== null) {
            $cl->setConsent($c['consent']);
        }
        $err = null;
        foreach ($c['calls'] as $call) {
            try {
                match ($call['op']) {
                    'track' => $cl->track($call['event'], $call['props'], $call['subject'], $call['purpose']),
                    'batch' => $cl->batch($call['events']),
                    default => $cl->identify($call['accountId'] ?? null, contact: $call['contact'] ?? null),
                };
            } catch (BivrothaException $e) {
                $err = $e;
            }
        }
        $seen = array_map(static fn ($l) => json_decode($l, true), file(self::$state . '/seen.jsonl', FILE_IGNORE_NEW_LINES));
        $this->assertCount($c['requests'], $seen);
        if (isset($c['errorStatus'])) {
            $this->assertSame($c['errorStatus'], $err?->status);
        } else {
            $this->assertNull($err);
        }
        if ($c['sameIdempotencyKey'] ?? false) {
            $this->assertCount(1, array_unique(array_map(static fn ($s) => $s[1]['idempotency-key'], $seen)));
        }
        if (isset($c['path'])) {
            $this->assertSame($c['path'], $seen[0][0]);
            $live || $this->assertSame('Bearer k', $seen[0][1]['authorization']);
        }
        if ($c['uuidv7'] ?? false) {
            $this->assertMatchesRegularExpression(self::V7, $seen[0][2]['eventId']);
        }
        if (isset($c['body'])) {
            $this->assertTrue(self::subset($c['body'], $seen[0][2]), json_encode($seen[0][2]));
        }
        if (isset($c['batchEvents'])) {
            $this->assertSame($c['batchEvents'], array_column($seen[0][2]['events'], 'eventName'));
        }
    }

    private static function subset(mixed $want, mixed $got): bool
    {
        if (!is_array($want) || array_is_list($want)) {
            return $want === $got;
        }
        foreach ($want as $k => $v) {
            if (!is_array($got) || !array_key_exists($k, $got) || !self::subset($v, $got[$k])) {
                return false;
            }
        }
        return true;
    }
}
