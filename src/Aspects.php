<?php

declare(strict_types=1);

namespace Bivrotha;

/** The aspect catalogue (/api/v1/aspects); get one from Client::aspects(). */
final class Aspects
{
    /**
     * @param \Closure(string, string, array, ?array): ?array $req method, path, query, body
     * @param \Closure(string, array): \Generator $paginate
     */
    public function __construct(private \Closure $req, private \Closure $paginate)
    {
    }

    /** One page: ['items', 'total', 'nextCursor']. */
    public function list(?string $search = null, ?string $domain = null, ?string $sensitivity = null, ?int $limit = null, ?string $cursor = null, string|array|null $type = null, ?string $origin = null): ?array
    {
        $type = is_array($type) ? implode(',', $type) : $type; // value types, comma-joined; $origin 'org' keeps the org's own aspects
        return ($this->req)('GET', '/aspects', compact('search', 'domain', 'sensitivity', 'limit', 'cursor', 'type', 'origin'), null);
    }

    /** Every matching aspect, paged lazily. */
    public function all(?string $search = null, ?string $domain = null, ?string $sensitivity = null, ?int $limit = null): \Generator
    {
        $q = array_filter(compact('search', 'domain', 'sensitivity', 'limit'), static fn ($v) => $v !== null);
        return ($this->paginate)('/aspects', $q);
    }

    /** One aspect with relations [out, in] and graph [nodes, edges] ($depth 1 or 2). */
    public function get(string $key, ?int $depth = null, string|array|null $types = null, ?float $minWeight = null): ?array
    {
        $types = is_array($types) ? implode(',', $types) : $types; // relation kinds; $minWeight narrows the edges
        return ($this->req)('GET', '/aspects/' . rawurlencode($key), ['depth' => $depth, 'types' => $types, 'minWeight' => $minWeight], null);
    }

    public function domains(): ?array
    {
        return ($this->req)('GET', '/aspects/domains', [], null);
    }

    /** $override: disabled?, label?, purposes?, explicitConsent? (null resets a field). */
    public function setOverride(string $key, array $override): ?array
    {
        return ($this->req)('PUT', '/aspects/' . rawurlencode($key) . '/override', [], $override);
    }

    public function clearOverride(string $key): void
    {
        ($this->req)('DELETE', '/aspects/' . rawurlencode($key) . '/override', [], null);
    }
}
