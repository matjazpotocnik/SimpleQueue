<?php

declare(strict_types=1);

namespace SimpleWire\Queue;

use ProcessWire\ProcessWire;
use ProcessWire\WireException;

/**
 * Worker — processes jobs from the queue.
 *
 * Receives Queue and ProcessWire via DI; uses $this->wire for config / logging.
 *
 * @package SimpleWire
 */
class Worker
{
    protected Queue $queue;

    /** @var ProcessWire */
    protected $wire;

    protected string $jobsPath;

    public function __construct(Queue $queue, ProcessWire $wire)
    {
        $this->queue    = $queue;
        $this->wire     = $wire;
        $this->jobsPath = $wire->config->paths->site . 'jobs/';
    }

    // ========================================
    // Processing
    // ========================================

    /**
     * Process up to $limit pending jobs.
     *
     * @return array processed, succeeded, failed, errors
     */
    public function process(int $limit = 10): array
    {
        $results = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'errors' => []];

        if ($limit < 1) return $results;
        $locked = false;
        try {
            $locked = $this->queue->driver->acquireWorkerLock();
            if (!$locked) return $results + ['message' => 'Queue worker is already running or its lock is unavailable'];
            $recovered = $this->queue->driver->recoverProcessing();
            if ($recovered) $this->log("Recovered {$recovered} interrupted jobs", 'recovery');
            foreach ($this->queue->driver->next($limit) as $candidate) {
                try {
                    if (!$this->queue->driver->markProcessing($candidate->id)) continue;
                    $job = $this->queue->driver->get($candidate->id);
                    if (!$job || $job->status !== Job::STATUS_PROCESSING) {
                        $this->storageFailure($candidate->id, 'Could not read the claimed job', $results);
                        continue;
                    }
                } catch (\Throwable $error) {
                    $this->storageFailure($candidate->id, $error->getMessage(), $results);
                    continue;
                }
                $results['processed']++;
                try {
                    $this->execute($job);
                } catch (\Throwable $error) {
                    try {
                        $this->handleFailure($job, $error, $results);
                    } catch (\Throwable $storageError) {
                        $this->storageFailure($job->id, $storageError->getMessage(), $results);
                    }
                    continue;
                }
                try {
                    if (!$this->queue->driver->markCompleted($job->id)) {
                        $this->storageFailure($job->id, 'Handler returned, but completion could not be stored; the job was retained', $results);
                        continue;
                    }
                } catch (\Throwable $error) {
                    $this->storageFailure($job->id, $error->getMessage(), $results);
                    continue;
                }
                $results['succeeded']++;
                $this->log("Job {$job->id} completed successfully", 'completed');
            }
        } catch (\Throwable $error) {
            $this->storageFailure('', $error->getMessage(), $results);
        } finally {
            if ($locked) {
                try { $this->queue->driver->releaseWorkerLock(); }
                catch (\Throwable $error) { $this->storageFailure('', 'Could not release worker lock: ' . $error->getMessage(), $results); }
            }
        }

        return $results;
    }

    // ========================================
    // Job execution
    // ========================================

    /** @throws \Throwable */
    protected function execute(Job $job): void
    {
        $handler = $this->loadHandler($job->handler);

        if (!$handler) {
            throw new WireException("Job handler not found: {$job->handler}");
        }

        if (!method_exists($handler, 'handle')) {
            throw new WireException("Job handler must have a handle() method");
        }

        $handler->handle($job->data);
    }

    protected function loadHandler(string $handlerName): ?object
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $handlerName)) return null;
        $file = $this->jobsPath . $handlerName . '.php';

        if (!file_exists($file)) {
            return null;
        }

        require_once $file;

        // Try with ProcessWire namespace first (standard handler convention)
        $class = "\\ProcessWire\\{$handlerName}";
        if (class_exists($class)) {
            return new $class();
        }

        // Try without namespace
        if (class_exists($handlerName)) {
            return new $handlerName();
        }

        return null;
    }

    // ========================================
    // Failure handling
    // ========================================

    protected function handleFailure(Job $job, \Throwable $error, array &$results): void
    {
        $message = substr($error->getMessage(), 0, 60000);
        if (!preg_match('//u', $message)) {
            $message = json_decode(json_encode($message, JSON_INVALID_UTF8_IGNORE | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        }
        $job->set('last_error', $message);

        if ($job->canRetry()) {
            // Exponential backoff, capped at 1 hour
            $delay = min(3600, (int) pow(2, $job->attempts) * 60);
            $job->set('execute_at', time() + $delay);
            $job->set('status', Job::STATUS_PENDING);
            $job->set('processed_at', null);
            if (!$this->queue->driver->save($job, Job::STATUS_PROCESSING)) {
                $this->storageFailure($job->id, 'Could not save retry; original job retained', $results);
                return;
            }

            $this->log(
                "Job {$job->id} failed (attempt {$job->attempts}/{$job->max_attempts}), " .
                "retrying in {$delay}s: {$message}",
                'retry'
            );
        } else {
            $job->set('status', Job::STATUS_FAILED);
            $job->set('processed_at', time());
            if (!$this->queue->driver->save($job, Job::STATUS_PROCESSING)) {
                $this->storageFailure($job->id, 'Could not store final failure; original job retained', $results);
                return;
            }
            $results['failed']++;
            $results['errors'][] = [
                'job_id'  => $job->id,
                'handler' => $job->handler,
                'error'   => $message,
            ];

            $this->log(
                "Job {$job->id} failed permanently after {$job->attempts} attempts: {$message}",
                'failed'
            );
        }
    }

    private function storageFailure(string $id, string $message, array &$results): void
    {
        $results['failed']++;
        $results['errors'][] = ['job_id' => $id, 'handler' => '', 'error' => $message];
        $this->log("Job {$id}: {$message}", 'storage');
    }

    // ========================================
    // Logging
    // ========================================

    protected function log(string $message, string $type = 'info'): void
    {
        $this->wire->log->save('queue', "[{$type}] {$message}");
    }
}
