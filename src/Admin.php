<?php

declare(strict_types=1);

namespace Bivrotha;

/** Plumbing of the generated management methods (AdminGen.php); see sdk/go/gen/mgmt_ops.json. */
trait Admin
{
    /** A query value: a list is comma-joined, a bool is true/false. */
    private static function adminQ(mixed $v): string
    {
        if (is_array($v)) {
            return implode(',', array_map(static fn ($x) => self::adminQ($x), $v));
        }
        return is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
    }

    /** ISO-8601 UTC with milliseconds; a string that does not parse is sent as it is. */
    private static function adminIso(mixed $v): mixed
    {
        try {
            $t = $v instanceof \DateTimeInterface ? $v : new \DateTimeImmutable((string) $v);
        } catch (\Exception) {
            return $v;
        }
        return \DateTimeImmutable::createFromInterface($t)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function adminParams(array $params, array $o): array
    {
        $p = $params + ($o['defaults'] ?? []);
        foreach ($o['time'] ?? [] as $k) {
            if (isset($p[$k])) {
                $p[$k] = self::adminIso($p[$k]);
            }
        }
        return $p;
    }

    private static function adminQuery(array $p, array $o, bool $rest): array
    {
        $q = $o['fixed'] ?? [];
        foreach ($p as $k => $v) {
            if ($v !== null && (!$rest || in_array($k, $o['query'] ?? [], true))) {
                $q[$o['rename'][$k] ?? $k] = self::adminQ($v);
            }
        }
        return $q;
    }

    /**
     * One management call: path ids fill the `{}` holes; $o['body'] is none (params are the query), rest
     * (params outside $o['query'] are the JSON body) or whole (params are the body).
     */
    private function mgmtCall(string $method, string $path, array $args, array $params, array $o): mixed
    {
        foreach ($args as $a) {
            $path = preg_replace('/\{\}/', strtr(rawurlencode($a), ['\\' => '\\\\', '$' => '\\$']), $path, 1);
        }
        $p = self::adminParams($params, $o);
        $mode = $o['body'];
        $body = match ($mode) {
            'whole' => $p,
            'rest' => array_diff_key($p, array_flip($o['query'] ?? [])),
            default => null,
        };
        return $this->send($method, $this->mgmt($path, self::adminQuery($p, $o, $mode !== 'none')), $body,
            in_array($method, ['POST', 'PUT', 'PATCH'], true) ? self::uuid7() : null);
    }

    /** Every item of a list, page by page; the filters go with every page. */
    private function mgmtPager(string $path, array $params, array $o): \Generator
    {
        return $this->paginate($path, self::adminQuery(self::adminParams($params, $o), $o, false));
    }
}
