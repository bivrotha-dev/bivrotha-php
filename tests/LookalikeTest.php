<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

/** Client whose transport records requests and answers with a canned body. */
final class RecordingClient extends Client
{
    public array $seen = [];
    public mixed $reply = null;

    protected function http(string $method, string $url, ?string $payload, array $headers): array
    {
        $this->seen[] = ['method' => $method, 'path' => parse_url($url, PHP_URL_PATH), 'body' => json_decode((string) $payload, true)];
        return [200, json_encode($this->reply), ''];
    }
}

/** The lookalike section of sdk/conformance.json. */
final class LookalikeTest extends TestCase
{
    public static function cases(): array
    {
        $file = file_exists(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        $out = [];
        foreach (json_decode((string) file_get_contents($file), true)['lookalike']['cases'] as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    #[DataProvider('cases')]
    public function testConformance(array $c): void
    {
        $cl = new RecordingClient(baseUrl: 'https://e', apiKey: 'k');
        $cl->reply = $c['response'] ?? null;
        $call = $c['call'];
        $o = $call['options'] ?? [];
        $run = static fn () => $call['op'] === 'lookalike'
            ? $cl->lookalike($call['context'] ?? null, ...$o)
            : $cl->lookalikeScore($call['seed'], ...$o);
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
}
