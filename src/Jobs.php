<?php

declare(strict_types=1);

namespace Bivrotha;

/** Long-running management operations (imports, exports, bulk requests): /api/v1/jobs; get it from Client::jobs(). */
final class Jobs
{
    /**
     * @param \Closure(string, string, array, ?array): ?array $req method, path, query, body
     * @param \Closure(float): void $sleep seconds
     */
    public function __construct(private \Closure $req, private \Closure $sleep)
    {
    }

    /** One page, newest first: ['items', 'total', 'nextCursor']; pass nextCursor back as $cursor. */
    public function list(?string $kind = null, ?string $status = null, ?int $limit = null, ?string $cursor = null): ?array
    {
        return ($this->req)('GET', '/jobs', compact('kind', 'status', 'limit', 'cursor'), null);
    }

    public function get(string $id): ?array
    {
        return ($this->req)('GET', '/jobs/' . rawurlencode($id), [], null);
    }

    /** Cancels a queued or running job; 409 conflict when it has already ended. */
    public function cancel(string $id): ?array
    {
        return ($this->req)('POST', '/jobs/' . rawurlencode($id) . '/cancel', [], null);
    }

    /**
     * Polls until the job has ended and returns it (succeeded, failed or cancelled: check 'status').
     * Throws BivrothaException with errorCode job_wait_timeout (status 0) after $timeoutMs; the job keeps running.
     */
    public function wait(string $id, int $timeoutMs = 300000, int $intervalMs = 2000): array
    {
        $until = microtime(true) + $timeoutMs / 1000;
        while (true) {
            $job = $this->get($id) ?? [];
            if (!in_array($job['status'] ?? '', ['queued', 'running'], true)) {
                return $job;
            }
            $left = $until - microtime(true);
            if ($left <= 0) {
                throw new BivrothaException(0, (string) json_encode(['error' => 'job_wait_timeout', 'message' => "job {$id} is still {$job['status']}"]));
            }
            ($this->sleep)(min($intervalMs / 1000, $left));
        }
    }
}
