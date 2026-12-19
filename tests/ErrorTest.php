<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\BivrothaException;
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
}
