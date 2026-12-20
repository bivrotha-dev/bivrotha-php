<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * 429 quota_exceeded (OP-45): the plan's quota on $meter is used up until $resetsAt (RFC 3339). Never
 * retried; $retryAfter is the seconds to the reset, for the caller to decide.
 */
final class QuotaExceeded extends BivrothaException
{
    public readonly ?string $meter;
    public readonly ?string $scope;
    public readonly ?int $limit;
    public readonly ?int $used;
    public readonly ?string $resetsAt;
    public readonly ?string $upgradeUrl;

    public function __construct(int $status, string $body, ?int $headerRetryAfter = null)
    {
        parent::__construct($status, $body, null, $headerRetryAfter);
        $j = json_decode($body, true);
        $j = is_array($j) ? $j : [];
        $this->meter = is_string($j['meter'] ?? null) ? $j['meter'] : null;
        $this->scope = is_string($j['scope'] ?? null) ? $j['scope'] : null;
        $this->limit = is_int($j['limit'] ?? null) ? $j['limit'] : null;
        $this->used = is_int($j['used'] ?? null) ? $j['used'] : null;
        $this->resetsAt = is_string($j['resetsAt'] ?? null) ? $j['resetsAt'] : null;
        $this->upgradeUrl = is_string($j['upgradeUrl'] ?? null) ? $j['upgradeUrl'] : null;
    }
}
