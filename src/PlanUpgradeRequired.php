<?php

declare(strict_types=1);

namespace Bivrotha;

/** 402 plan_upgrade_required: the org's plan lacks $feature; $requiredPlan includes it. */
final class PlanUpgradeRequired extends BivrothaException
{
    public readonly ?string $requiredPlan;
    public readonly ?string $feature;

    public function __construct(int $status, string $body)
    {
        parent::__construct($status, $body);
        $j = json_decode($body, true);
        $this->requiredPlan = isset($j['requiredPlan']) ? (string) $j['requiredPlan'] : null;
        $this->feature = isset($j['feature']) ? (string) $j['feature'] : null;
    }
}
