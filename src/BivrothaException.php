<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * Thrown for non-retryable (or exhausted) HTTP failures. $code, $fields, $requestId and $docs come
 * from the API error shape {error, message, fields:[{path, rule}], requestId, docs}.
 */
final class BivrothaException extends \RuntimeException
{
    public readonly string $errorCode;
    /** @var list<array{path: string, rule?: string}> */
    public readonly array $fields;
    public readonly ?string $requestId;
    public readonly ?string $docs;

    public function __construct(public readonly int $status, public readonly string $body)
    {
        $j = json_decode($body, true);
        $j = is_array($j) ? $j : [];
        $this->errorCode = (string) ($j['error'] ?? $j['code'] ?? "http_{$status}");
        $this->fields = array_values(array_filter(
            is_array($j['fields'] ?? null) ? $j['fields'] : [],
            static fn ($f) => is_array($f) && isset($f['path']),
        ));
        $this->requestId = isset($j['requestId']) ? (string) $j['requestId'] : null;
        $this->docs = isset($j['docs']) ? (string) $j['docs'] : null;
        $msg = (string) ($j['message'] ?? substr($body, 0, 500));
        parent::__construct("bivrotha: http {$status} {$this->errorCode}: " . ($msg !== '' ? $msg : $this->errorCode));
    }

    public function retryable(): bool
    {
        return $this->status === 408 || $this->status === 429 || $this->status >= 500;
    }
}
