<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * Thrown for non-retryable (or exhausted) HTTP failures. $code, $fields, $requestId and $docs come
 * from the API error shape {error, message, fields:[{path, rule}], requestId, docs, retryable, retryAfter}.
 */
class BivrothaException extends \RuntimeException
{
    public readonly string $errorCode;
    /** @var list<array{path: string, rule?: string}> */
    public readonly array $fields;
    public readonly ?string $requestId;
    public readonly ?string $docs;
    /** Seconds to wait before trying again, from the body's retryAfter; 0 when it names none. */
    public readonly int $retryAfter;
    private readonly ?bool $bodyRetryable;

    public function __construct(public readonly int $status, public readonly string $body, ?string $code = null)
    {
        $j = json_decode($body, true);
        $j = is_array($j) ? $j : [];
        $this->errorCode = $code ?? (string) ($j['error'] ?? $j['code'] ?? "http_{$status}");
        $this->fields = array_values(array_filter(
            is_array($j['fields'] ?? null) ? $j['fields'] : [],
            static fn ($f) => is_array($f) && isset($f['path']),
        ));
        $this->requestId = isset($j['requestId']) ? (string) $j['requestId'] : null;
        $this->docs = isset($j['docs']) ? (string) $j['docs'] : null;
        $this->bodyRetryable = is_bool($j['retryable'] ?? null) ? $j['retryable'] : null;
        $this->retryAfter = is_numeric($j['retryAfter'] ?? null) && $j['retryAfter'] > 0 ? (int) ceil((float) $j['retryAfter']) : 0;
        $msg = (string) ($j['message'] ?? substr($body, 0, 500));
        parent::__construct("bivrotha: http {$status} {$this->errorCode}: " . ($msg !== '' ? $msg : $this->errorCode));
    }

    /** The one place an HTTP failure becomes an exception; 403 keeps its code (server_only, forbidden). */
    public static function fromResponse(int $status, string $body): self
    {
        $e = new self($status, $body);
        if ($e->errorCode === 'plan_upgrade_required') {
            return new PlanUpgradeRequired($status, $body);
        }
        if ($status === 400 && in_array('invalid_cursor', array_column($e->fields, 'rule'), true)) {
            return new InvalidCursor($status, $body, 'invalid_cursor');
        }
        return $e;
    }

    /** The body's retryable when the server sent it, else true for 408, 429 and 5xx. */
    public function retryable(): bool
    {
        return $this->bodyRetryable ?? $this->status === 408 || $this->status === 429 || $this->status >= 500;
    }
}
