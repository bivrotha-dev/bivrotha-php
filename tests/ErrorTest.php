<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
use Bivrotha\Client;
use Bivrotha\QuotaExceeded;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

final class ErrorTest extends TestCase
{
    public function testParsesApiErrorShape(): void
    {
        $e = new BivrothaException(400, '{"error":"invalid_request","message":"bad",'
            . '"fields":[{"path":"x","rule":"r"}],"requestId":"rq","docs":"https://d"}');
        $this->assertSame(['invalid_request', 'rq', 'https://d'], [$e->errorCode, $e->requestId, $e->docs]);
        $this->assertSame([['path' => 'x', 'rule' => 'r']], $e->fields);
        $this->assertStringContainsString('bad', $e->getMessage());
        $this->assertFalse($e->retryable());
    }

    public function testNonJsonBody(): void
    {
        $e = new BivrothaException(503, 'down');
        $this->assertSame('http_503', $e->errorCode);
        $this->assertTrue($e->retryable());
    }

    public function testRetryableAndRetryAfterComeFromTheBody(): void
    {
        $e = new BivrothaException(429, '{"error":"rate_limited","retryable":true,"retryAfter":12}');
        $this->assertTrue($e->retryable());
        $this->assertSame(12, $e->retryAfter);
        $this->assertFalse((new BivrothaException(503, '{"error":"profile_unavailable","retryable":false}'))->retryable());
        $this->assertTrue((new BivrothaException(400, '{"error":"x","retryable":true}'))->retryable());
        $old = new BivrothaException(502, '{"error":"upstream_error"}');
        $this->assertTrue($old->retryable());
        $this->assertSame(0, $old->retryAfter);
    }

    /** OP-45: a 429 quota_exceeded is never retried and carries its detail; rate_limited is retried. */
    public function testQuotaExceededIsNotRetriedButRateLimitedIs(): void
    {
        $quota = json_encode(['error' => 'quota_exceeded', 'meter' => 'accepted_events', 'scope' => 'plan', 'limit' => 100000,
            'used' => 100000, 'resetsAt' => '2027-01-01T00:00:00Z', 'upgradeUrl' => 'https://app.bivrotha.com/billing']);
        $cl = new class (baseUrl: 'https://e', apiKey: 'k', sleep: static fn () => null) extends Client {
            public int $calls = 0;
            public array $answers = [];

            protected function http(string $method, string $url, ?string $payload, array $headers): array
            {
                return $this->answers[$this->calls++] ?? [200, '{}', '', null];
            }
        };
        $cl->answers = [[429, $quota, '', '1080000'], [429, '{"error":"rate_limited","retryable":true,"retryAfter":1}', '', null], [200, '{}', '', null]];
        try {
            $cl->lookalikeScore('best_customers');
            $this->fail('expected QuotaExceeded');
        } catch (QuotaExceeded $e) {
            $this->assertInstanceOf(BivrothaException::class, $e);
            $this->assertFalse($e->retryable());
            $this->assertSame(1080000, $e->retryAfter);
            $this->assertSame(['accepted_events', 'plan', 100000, 100000, '2027-01-01T00:00:00Z', 'https://app.bivrotha.com/billing'],
                [$e->meter, $e->scope, $e->limit, $e->used, $e->resetsAt, $e->upgradeUrl]);
        }
        $this->assertSame(1, $cl->calls);
        $cl->lookalikeScore('best_customers');
        $this->assertSame(3, $cl->calls);
        $this->assertFalse((new BivrothaException(429, '{"error":"quota_exceeded"}'))->retryable());
    }
}
