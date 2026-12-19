<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
use Bivrotha\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

/** Client whose transport records requests and answers with a canned body. */
final class RecordingClient extends Client
{
    public array $seen = [];
    public mixed $reply = null;
    public int $status = 200;

    protected function http(string $method, string $url, ?string $payload, array $headers): array
    {
        $this->seen[] = ['method' => $method, 'path' => parse_url($url, PHP_URL_PATH), 'body' => json_decode((string) $payload, true)];
        return [$this->status, json_encode($this->reply), ''];
    }
}

/** The lookalike and recommend sections of sdk/conformance.json. */
final class LookalikeTest extends TestCase
{
    public static function cases(): array
    {
        $file = file_exists(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        $out = [];
        $doc = json_decode((string) file_get_contents($file), true);
        foreach ([...$doc['lookalike']['cases'], ...$doc['recommend']['cases']] as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    #[DataProvider('cases')]
    public function testConformance(array $c): void
    {
        if (isset($c['visitorToken'])) {
            self::markTestSkipped('server SDKs send no visitor token');
        }
        $cl = new RecordingClient(baseUrl: 'https://e', apiKey: 'k', sleep: static fn () => null);
        $cl->reply = $c['response'] ?? null;
        $cl->status = $c['status'] ?? 200;
        $call = $c['call'];
        $o = $call['options'] ?? [];
        $run = static fn () => match ($call['op']) {
            'lookalike' => $cl->lookalike($call['context'] ?? null, ...$o),
            'recommend' => $cl->recommend(...self::recommendArgs($call['body'])),
            default => $cl->lookalikeScore($call['seed'], ...$o),
        };
        if (is_array($c['error'] ?? null)) {
            try {
                $run();
                self::fail('expected an error');
            } catch (BivrothaException $e) {
                self::assertSame([$c['error']['status'], $c['error']['code']], [$e->status, $e->errorCode]);
            }
            self::assertEquals([$c['request']], $cl->seen);
            return;
        }
        if ($c['error'] ?? false) {
            try {
                $run();
                self::fail('expected an error');
            } catch (\InvalidArgumentException) {
            }
            self::assertSame([], $cl->seen);
            return;
        }
        self::assertEquals($c['result'], $run());
        self::assertEquals([$c['request']], $cl->seen);
    }

    /** Named arguments for recommend(); everything else rides in $extra. */
    private static function recommendArgs(array $body): array
    {
        $named = array_intersect_key($body, array_flip(['slot', 'catalog', 'subject', 'limit', 'purpose']));
        return [...$named, 'extra' => array_diff_key($body, $named)];
    }
}
