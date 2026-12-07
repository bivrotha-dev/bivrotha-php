<?php

declare(strict_types=1);

namespace Bivrotha;

/** Thrown for non-retryable (or exhausted) HTTP failures. */
final class BivrothaException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $body)
    {
        parent::__construct("bivrotha: http {$status}: {$body}");
    }
}
