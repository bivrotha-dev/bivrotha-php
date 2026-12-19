<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * The answer of a batch, an import or a waiting write (the edge schema Receipts). `replayed` is true when
 * every event was a duplicate (a retry that already landed); `payloadMismatches` counts duplicates whose
 * body differs from the first one. A duplicate entry of `$events` carries payloadMatches, duplicateOf and
 * firstReceivedAt. On a write that waited (EV-19) `reached`, `waitedMs`, `skipped` and `fate()` say what became of it.
 */
final class Receipts
{
    public readonly int $accepted;
    public readonly int $quarantined;
    public readonly int $duplicate;
    public readonly int $test;
    public readonly int $rejected;
    public readonly int $valid;
    public readonly int $anonymous;
    public readonly int $sampled;
    public readonly int $overBudget;
    public readonly bool $dryRun;
    public readonly int $policyVersion;
    public readonly bool $replayed;
    public readonly int $payloadMismatches;
    /** @var list<array<string,mixed>> */
    public readonly array $events;
    public readonly ?string $requestId;
    public readonly bool $reached;
    public readonly int $waitedMs;
    /** 'busy': the edge held its maximum of waiting requests and did not wait. */
    public readonly ?string $skipped;

    /** @param array<string,mixed> $body the edge's JSON answer; $notSent: events dropped locally for lack of consent (imports) */
    public function __construct(array $body, public readonly int $notSent = 0)
    {
        foreach (['accepted', 'quarantined', 'duplicate', 'test', 'rejected', 'valid', 'anonymous', 'sampled', 'overBudget', 'policyVersion', 'payloadMismatches'] as $k) {
            $this->$k = (int) ($body[$k] ?? 0);
        }
        $this->dryRun = (bool) ($body['dryRun'] ?? false);
        $this->replayed = (bool) ($body['replayed'] ?? false);
        $this->events = array_values(is_array($body['events'] ?? null) ? $body['events'] : []);
        $this->requestId = isset($body['requestId']) ? (string) $body['requestId'] : null;
        $w = is_array($body['wait'] ?? null) ? $body['wait'] : [];
        $this->reached = (bool) ($w['reached'] ?? false);
        $this->waitedMs = (int) ($w['waitedMs'] ?? 0);
        $this->skipped = isset($w['skipped']) ? (string) $w['skipped'] : null;
    }

    /** The first event's fate (['status' => 'processed'|'queued'|..., 'reason'?]); null when the edge did not accept it. */
    public function fate(): ?array
    {
        $f = $this->events[0]['fate'] ?? null;
        return is_array($f) ? $f : null;
    }

    /** The duplicate receipts: ['index', 'status' => 'duplicate', 'duplicateOf', 'payloadMatches', 'firstReceivedAt']. */
    public function duplicates(): array
    {
        return array_values(array_filter($this->events, static fn ($e) => ($e['status'] ?? '') === 'duplicate'));
    }
}
