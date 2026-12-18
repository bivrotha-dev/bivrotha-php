<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\Sse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

final class SseTest extends TestCase
{
    public function testParsesSplitChunks(): void
    {
        $p = new Sse();
        $this->assertSame([], $p->feed("event: change\nid: 7\nda"));
        $evs = $p->feed("ta: {\"a\":1}\n\n: ping\n\nevent: change\r\ndata: x\r\n\r\n");
        $this->assertSame([
            ['event' => 'change', 'id' => '7', 'data' => '{"a":1}'],
            ['event' => 'change', 'id' => '', 'data' => 'x'],
        ], $evs);
    }
}
