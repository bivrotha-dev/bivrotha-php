<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ManagementTest.php';

/** The consentErrors and consentGet sections of sdk/conformance.json (CS-33, F-P53). */
final class ConsentTest extends TestCase
{
    private static function section(string $name): array
    {
        $file = is_file(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        $out = [];
        foreach (json_decode((string) file_get_contents($file), true)[$name]['cases'] as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    public static function errorCases(): array
    {
        return self::section('consentErrors');
    }

    public static function getCases(): array
    {
        return self::section('consentGet');
    }

    private static function client(array $exchanges): ScriptedClient
    {
        $cl = new ScriptedClient(baseUrl: 'https://edge', apiKey: 'k', sleep: static fn () => null);
        $cl->exchanges = $exchanges;
        return $cl;
    }

    #[DataProvider('errorCases')]
    public function testConsentErrors(array $c): void
    {
        $cl = self::client(array_map(static fn ($r) => [
            'status' => $r['status'], 'response' => $r['body'],
            'headers' => array_change_key_case($r['headers'] ?? []),
        ], $c['responses']));
        try {
            $cl->revoke($c['call']['subject'], null, $c['call']['erase']);
            self::fail('expected an error');
        } catch (BivrothaException $e) {
            self::assertSame([$c['error']['status'], $c['error']['code']], [$e->status, $e->errorCode]);
            if (isset($c['error']['message'])) {
                self::assertStringContainsString($c['error']['message'], $e->getMessage());
            }
            if (isset($c['error']['retryAfter'])) {
                self::assertSame($c['error']['retryAfter'], $e->retryAfter);
            }
        }
        self::assertCount($c['requests'], $cl->seen);
        $r = $c['request'];
        self::assertSame([$r['method'], $r['path'], $r['body']], [$cl->seen[0]['method'], $cl->seen[0]['path'], $cl->seen[0]['body']]);
    }

    #[DataProvider('getCases')]
    public function testConsentGet(array $c): void
    {
        $cl = self::client([['status' => $c['status'], 'response' => $c['response']]]);
        self::assertEquals($c['result'], $cl->consentGet($c['call']['subject']));
        self::assertSame([$c['request']['method'], $c['request']['path']], [$cl->seen[0]['method'], $cl->seen[0]['path']]);
    }
}
