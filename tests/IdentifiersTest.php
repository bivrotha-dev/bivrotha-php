<?php

declare(strict_types=1);

namespace Bivrotha\Tests;

use Bivrotha\Identifiers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bivrotha.php';

final class IdentifiersTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function cases(): array
    {
        $file = is_file(__DIR__ . '/../testdata/conformance.json') ? __DIR__ . '/../testdata/conformance.json' : __DIR__ . '/../../conformance.json';
        $out = [];
        foreach (json_decode((string) file_get_contents($file), true)['identifierHelpers']['cases'] as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    /** @param array<string, mixed> $c */
    #[DataProvider('cases')]
    public function testConformance(array $c): void
    {
        $got = match ($c['fn']) {
            'normalizeEmail' => Identifiers::normalizeEmail($c['input']),
            'normalizePhone' => Identifiers::normalizePhone($c['input'], $c['defaultCallingCode'] ?? null),
            'hashIdentifier' => Identifiers::hashIdentifier($c['kind'], $c['input'], $c['defaultCallingCode'] ?? null),
            default => Identifiers::scrubPii($c['input'], $c['allow'] ?? [], $c['deny'] ?? []),
        };
        $this->assertSame($c['expect'], $got);
    }
}
