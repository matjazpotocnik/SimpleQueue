<?php

declare(strict_types=1);

namespace SimpleWire\Queue;

/**
 * QueueDriver — interface all queue storage drivers must implement.
 *
 * @package SimpleWire
 */
interface QueueDriver
{
    /**
     * Push a job onto the queue.
     *
     * @param Job $job The job to queue
     * @return bool Success status
     */
    public function push(Job $job): bool;

    public function save(Job $job, string $fromStatus): bool;

    public function acquireWorkerLock(): bool;

    public function releaseWorkerLock(): void;

    public function recoverProcessing(int $limit = 100): int;

    /**
     * Get the next job(s) ready for processing.
     *
     * @param int $limit Maximum number of jobs to fetch
     * @return Job[]
     */
    public function next(int $limit = 1): array;

    /**
     * Atomically mark a job as processing.
     *
     * @param string $id Job ID
     * @return bool True if the transition succeeded
     */
    public function markProcessing(string $id): bool;

    /**
     * Mark a job as completed.
     *
     * @param string $id Job ID
     * @return bool Success status
     */
    public function markCompleted(string $id): bool;

    /**
     * Mark a job as permanently failed.
     *
     * @param string $id    Job ID
     * @param string $error Error message
     * @return bool Success status
     */
    public function markFailed(string $id, string $error): bool;

    /**
     * Get a job by ID (searches all status buckets).
     *
     * @param string $id Job ID
     * @return Job|null
     */
    public function get(string $id): ?Job;

    /**
     * Delete a job by ID.
     *
     * @param string $id Job ID
     * @return bool Success status
     */
    public function delete(string $id): bool;

    /**
     * Get jobs filtered by status.
     *
     * @param string $status  pending | processing | completed | failed
     * @param int    $limit
     * @return Job[]
     */
    public function getByStatus(string $status, int $limit = 100): array;

    /**
     * Get queue statistics (counts by status).
     *
     * @return array{pending: int, processing: int, completed: int, failed: int, total: int}
     */
    public function stats(): array;

    /**
     * Clear all jobs of a given status.
     *
     * @param string $status
     * @return int Number of jobs removed
     */
    public function clear(string $status): int;

    /**
     * Prune old completed jobs.
     *
     * @param int $olderThan Delete jobs older than this many seconds (default: 7 days)
     * @return int Number of jobs pruned
     */
    public function prune(int $olderThan = 604800): int;
}
