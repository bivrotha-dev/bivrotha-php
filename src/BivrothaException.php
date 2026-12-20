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
    /** Seconds to wait before trying again: the Retry-After header, else the body's retryAfter; 0 when neither. */
    public readonly int $retryAfter;
    private readonly ?bool $bodyRetryable;

    public function __construct(public readonly int $status, public readonly string $body, ?string $code = null, ?int $headerRetryAfter = null)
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
        $fromBody = is_numeric($j['retryAfter'] ?? null) && $j['retryAfter'] > 0 ? (int) ceil((float) $j['retryAfter']) : 0;
        $this->retryAfter = $headerRetryAfter !== null && $headerRetryAfter > 0 ? $headerRetryAfter : $fromBody; // the header beats the body
        $msg = (string) ($j['message'] ?? substr($body, 0, 500));
        parent::__construct("bivrotha: http {$status} {$this->errorCode}: " . ($msg !== '' ? $msg : $this->errorCode));
    }

    /** The one place an HTTP failure becomes an exception; 403 keeps its code (server_only, forbidden). */
    public static function fromResponse(int $status, string $body, ?string $retryAfter = null): self
    {
        $header = $retryAfter !== null && ctype_digit(trim($retryAfter)) ? (int) trim($retryAfter) : null;
        $e = new self($status, $body, null, $header);
        if ($e->errorCode === 'plan_upgrade_required') {
            return new PlanUpgradeRequired($status, $body, $header);
        }
        if ($status === 429 && $e->errorCode === 'quota_exceeded') {
            return new QuotaExceeded($status, $body, $header);
        }
        if ($status === 400 && in_array('invalid_cursor', array_column($e->fields, 'rule'), true)) {
            return new InvalidCursor($status, $body, 'invalid_cursor', $header);
        }
        return $e;
    }

    /** The body's retryable when the server sent it, else true for 408, 429 and 5xx. */
    public function retryable(): bool
    {
        // the hourly erase budget does not refill by retrying; a used-up quota stays used up until resetsAt (OP-45)
        if ($this->errorCode === 'erase_rate_limited' || $this->errorCode === 'quota_exceeded') {
            return false;
        }
        return $this->bodyRetryable ?? ($this->status === 408 || $this->status === 429 || $this->status >= 500);
    }
}
