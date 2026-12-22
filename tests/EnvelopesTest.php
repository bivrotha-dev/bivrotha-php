<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
use Bivrotha\Envelopes;
use Bivrotha\Webhook;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

final class EnvelopesTest extends TestCase
{
    private static function fixture(): array
    {
        $f = is_file(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        return json_decode((string) file_get_contents($f), true);
    }

    private static function env(string $id): array
    {
        return ['id' => $id, 'type' => 'acme.form.submitted', 'occurred_at' => '2026-12-19T10:00:00Z', 'person' => ['id' => 'acc_1']];
    }

    /** A fake network answering $status/$answer and recording each request into $seen. */
    private static function fake(int $status, mixed $answer, array &$seen): callable
    {
        return static function (string $url, array $headers, string $body) use ($status, $answer, &$seen): array {
            $seen[] = [$url, $headers, $body];
            return [$status, is_string($answer) ? $answer : json_encode($answer)];
        };
    }

    public function testSignsTheRawBodyAndReturnsThePerItemResultsOfABatch(): void
    {
        $seen = [];
        $answer = ['accepted' => 1, 'results' => [['id' => 'a', 'status' => 'accepted', 'events' => 1], ['id' => 'b', 'status' => 'ignored', 'events' => 0]]];
        $r = Envelopes::sendEnvelopes('https://e/x', 'whsec', [self::env('a'), self::env('b')], 1766138400, self::fake(202, $answer, $seen));
        $this->assertSame(['accepted', 'ignored'], array_column($r, 'status'));
        [, $headers, $body] = $seen[0];
        $this->assertCount(2, json_decode($body, true));
        $this->assertSame('application/json', $headers['Content-Type']);
        $this->assertTrue(Webhook::verify('whsec', $body, $headers[Webhook::SIGNATURE_HEADER], 300, 1766138400));
    }

    public function testOneEnvelopeIsPostedAsAnObject(): void
    {
        $seen = [];
        Envelopes::sendEnvelopes('u', 's', [self::env('a')], null, self::fake(202, ['accepted' => 1], $seen));
        $this->assertSame('a', json_decode($seen[0][2], true)['id']);
    }

    public function testRefusesAnEmptyOrOversizedBatchWithoutARequest(): void
    {
        $seen = [];
        foreach ([[], array_map(static fn ($i) => self::env((string) $i), range(0, 100))] as $batch) {
            try {
                Envelopes::sendEnvelopes('u', 's', $batch, null, self::fake(202, [], $seen));
                $this->fail('expected too_many');
            } catch (BivrothaException $e) {
                $this->assertSame('too_many', $e->errorCode);
            }
        }
        $this->assertSame([], $seen);
    }

    public function testSignedEnvelopeBatchConformance(): void
    {
        foreach (self::fixture()['signedEnvelopeBatch']['cases'] as $c) {
            $seen = [];
            $sent = array_map(static fn ($i) => self::env('e' . ($i + 1)), $c['envelopes'] > 0 ? range(0, $c['envelopes'] - 1) : []);
            $post = self::fake($c['status'] ?? 202, $c['answer'] ?? new \stdClass(), $seen);
            if (isset($c['error'])) {
                try {
                    Envelopes::sendEnvelopes('u', 's', $sent, null, $post);
                    $this->fail($c['name'] . ': expected ' . $c['error']);
                } catch (BivrothaException $e) {
                    $this->assertSame($c['error'], $e->errorCode, $c['name']);
                }
            } else {
                $this->assertSame($c['returns'], Envelopes::sendEnvelopes('u', 's', $sent, null, $post), $c['name']);
            }
            if (array_key_exists('request', $c) && $c['request'] === null) {
                $this->assertSame([], $seen, $c['name']);
            }
        }
    }

    public function testWebhookRotationVectors(): void
    {
        foreach (self::fixture()['webhookRotation']['cases'] as $c) {
            $this->assertSame($c['expect'], Webhook::verify($c['secret'], $c['body'], $c['header'], 300, $c['now']), $c['name']);
        }
    }

    public function testConstructEventRunsEverySharedWebhookCase(): void
    {
        $cases = self::fixture()['webhooks']['cases'];
        $this->assertGreaterThanOrEqual(17, count($cases));
        foreach ($cases as $c) {
            $t = $c['now'] + ($c['skew'] ?? 0);
            $sig = match ($c['signature']) {
                'v1' => Webhook::sign($c['secret'], $c['body'], $t),
                'v1_overlap' => Webhook::sign('another', $c['body'], $t) . ',v1=' . explode(',v1=', Webhook::sign($c['secret'], $c['body'], $t))[1],
                'bad' => Webhook::sign('another', $c['body'], $t),
                'sha256' => 'sha256=' . hash_hmac('sha256', $c['body'], $c['secret']),
                default => null,
            };
            $seen = ($c['tamper'] ?? false) ? $c['body'] . ' ' : $c['body'];
            $bare = $c['bare'] ?? false;
            $call = static fn () => Webhook::constructEvent($c['secret'], $seen, $bare ? [] : $c['headers'], $sig, $bare ? $c['event'] : null, null, $c['strict'] ?? false, 300, $c['now']);
            if (isset($c['expect']['error'])) {
                try {
                    $call();
                    $this->fail($c['name'] . ': expected ' . $c['expect']['error']);
                } catch (BivrothaException $e) {
                    $this->assertSame($c['expect']['error'], $e->errorCode, $c['name']);
                }
            } else {
                $ev = $call();
                $this->assertSame($c['expect']['type'], $ev['type'], $c['name']);
                $this->assertSame($c['expect']['family'], $ev['family'], $c['name']);
                $this->assertSame($c['expect']['deliveryId'], $ev['deliveryId'], $c['name']);
            }
        }
    }

    public function testSignReproducesAVectorSignature(): void
    {
        $c = self::fixture()['webhookRotation']['cases'][0];
        preg_match('/v1=(\w+)/', $c['header'], $m);
        $this->assertSame("t={$c['now']},v1={$m[1]}", Webhook::sign('whsec_new', $c['body'], $c['now']));
    }

    public function testVerifyRejectsAStaleTamperedOrMissingHeader(): void
    {
        $h = Webhook::sign('s', '{}', 1000);
        $this->assertTrue(Webhook::verify('s', '{}', $h, 300, 1000));
        $this->assertFalse(Webhook::verify('s', '{}', $h, 300, 1301));
        $this->assertTrue(Webhook::verify('s', '{}', $h, 400, 1301));
        $this->assertFalse(Webhook::verify('s', '{ }', $h, 300, 1000));
        $this->assertFalse(Webhook::verify('s', '{}', null, 300, 1000));
        $this->assertFalse(Webhook::verify('s', '{}', 't=1000', 300, 1000));
    }
}
