<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\Client;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

final class EnvTest extends TestCase
{
    private const NAMES = [
        'API_KEY', 'PROPERTY_ID', 'EDGE_URL', 'API_URL', 'TOKEN', 'ORG', 'API_TOKEN',
    ];

    protected function setUp(): void
    {
        foreach (['BIVROTHA_', 'NET_'] as $p) {
            foreach (self::NAMES as $n) {
                putenv($p . $n);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->setUp();
    }

    public function testNewNamesWin(): void
    {
        putenv('NET_ORG=old');
        self::assertSame('old', Client::envDefault('ORG'));
        putenv('BIVROTHA_ORG=new');
        self::assertSame('new', Client::envDefault('ORG'));
        putenv('NET_API_TOKEN=legacy');
        self::assertSame('legacy', Client::envDefault('TOKEN'));
    }

    public function testEdgeUrlIsOptional(): void
    {
        $url = new \ReflectionProperty(Client::class, 'baseUrl');
        self::assertSame(Client::DEFAULT_EDGE_URL, $url->getValue(new Client(apiKey: 'bvk_x')));
    }

    public function testClientReadsSharedVariables(): void
    {
        self::expectNotToPerformAssertions();
        putenv('BIVROTHA_API_KEY=bvk_env');
        putenv('BIVROTHA_PROPERTY_ID=p_env');
        new Client();
    }

    public function testApiKeyPrefixWarnsOnce(): void
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
            $warnings[] = $msg;
            return true;
        }, E_USER_WARNING);
        try {
            new Client(apiKey: 'bvk_x');
            self::assertSame([], $warnings);
            new Client(apiKey: 'bvp_x');
        } finally {
            restore_error_handler();
        }
        self::assertSame(['bivrotha: apiKey: expected a bvk_ secret key'], $warnings);
    }
}
