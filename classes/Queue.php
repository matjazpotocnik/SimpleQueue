<?php

declare(strict_types=1);

namespace SimpleWire\Queue;

use ProcessWire\ProcessWire;
use ProcessWire\WireCache;

/**
 * Queue — background job queue and asynchronous task processing for ProcessWire.
 *
 * Supports file and database storage, priority levels, delayed execution,
 * automatic retry with exponential backoff, and LazyCron-based processing.
 *
 * @package SimpleWire
 */
class Queue
{

    /** @var ProcessWire */
    protected $wire;

    public QueueDriver $driver;
    protected Worker $worker;
    protected array $config = [];
    protected bool $paused  = false;
    protected bool $deferLazyCron = false;

    public function __construct(ProcessWire $wire, array $config = [])
    {
        $this->wire   = $wire;
        $this->config = array_merge(static::getDefaults(), $config);
        $this->driver = $this->createDriver();
        $this->worker = new Worker($this, $wire);

        $this->initJobsDir();
        $this->registerHooks();
    }

    // ========================================
    // Configurable Interface
    // ========================================

    public static function getDefaults(): array
    {
        return [
            'queue_driver'            => 'FileDriver',
            'queue_processOnLazyCron' => true,
            'queue_lazyCronInterval'  => 'everyMinute',
            'queue_jobsPerRun'        => 10,
            'queue_autoPrune'         => true,
            'queue_pruneAfter'        => 604800,
        ];
    }

    // ========================================
    // Public Queue API
    // ========================================

    /**
     * Push a job onto the queue.
     *
     * @param string $handler  Job handler class name (file in /site/jobs/)
     * @param array  $data     Payload passed to the handler's handle() method
     * @param array  $options  priority, delay (seconds), at (timestamp/string), max_attempts
     * @return string|false Job ID on success, false on failure
     */
    public function push(string $handler, array $data = [], array $options = []): string|false
    {
        $jobData = [
            'handler'      => $handler,
            'data'         => $data,
            'priority'     => $options['priority']     ?? Job::PRIORITY_NORMAL,
            'max_attempts' => $options['max_attempts'] ?? 3,
        ];

        if (isset($options['delay'])) {
            $jobData['execute_at'] = time() + (int) $options['delay'];
        } elseif (isset($options['at'])) {
            $schedule = $options['at'];
            $at = is_numeric($schedule) ? (int) $schedule : (is_string($schedule) ? strtotime($schedule) : false);
            if ($at === false) {
                $this->log("Invalid 'at' value for {$handler}");
                return false;
            }
            $jobData['execute_at'] = $at;
        }

        $job = new Job($jobData);

        if ($this->driver->push($job)) {
            $this->log("Job {$job->id} pushed to queue: {$handler}");
            return $job->id;
        }

        return false;
    }

    /**
     * Process jobs from the queue.
     *
     * @param int $limit Maximum number of jobs to process
     * @return array Results: processed, succeeded, failed, errors
     */
    public function process(int $limit = 10): array
    {
        if ($this->isPaused()) {
            return ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'errors' => [], 'message' => 'Queue is paused'];
        }

        return $this->worker->process($limit);
    }

    public function deferLazyCron(): void
    {
        $this->deferLazyCron = true;
    }

    /** Get a job by ID. */
    public function get(string $id): ?Job
    {
        return $this->driver->get($id);
    }

    /** Delete a job by ID. */
    public function delete(string $id): bool
    {
        $result = $this->driver->delete($id);
        if ($result) $this->log("Job {$id} deleted");
        return $result;
    }

    /** Retry a failed job. */
    public function retry(string $id): bool
    {
        $job = $this->driver->get($id);

        if (!$job || $job->status !== Job::STATUS_FAILED) {
            return false;
        }

        $job->set('status', Job::STATUS_PENDING);
        $job->set('attempts', 0);
        $job->set('execute_at', time());
        $job->set('last_error', null);
        $job->set('processed_at', null);
        $result = $this->driver->save($job, Job::STATUS_FAILED);

        if ($result) $this->log("Job {$id} queued for retry");
        return $result;
    }

    /** Get pending jobs. */
    public function pending(int $limit = 100): array
    {
        return $this->driver->getByStatus(Job::STATUS_PENDING, $limit);
    }

    /** Get in-progress jobs. */
    public function processing(int $limit = 100): array
    {
        return $this->driver->getByStatus(Job::STATUS_PROCESSING, $limit);
    }

    /** Get completed jobs. */
    public function completed(int $limit = 100): array
    {
        return $this->driver->getByStatus(Job::STATUS_COMPLETED, $limit);
    }

    /** Get failed jobs. */
    public function failed(int $limit = 100): array
    {
        return $this->driver->getByStatus(Job::STATUS_FAILED, $limit);
    }

    /** Get queue statistics (counts by status). */
    public function stats(): array
    {
        return $this->driver->stats();
    }

    /**
     * Clear jobs by status.
     *
     * @param string $status  pending | processing | completed | failed
     */
    public function clear(string $status): int
    {
        $count = $this->driver->clear($status);
        $this->log("Cleared {$count} {$status} jobs");
        return $count;
    }

    /**
     * Prune old completed jobs.
     *
     * @param int $olderThan Seconds (default: 604800 = 7 days)
     */
    public function prune(int $olderThan = 604800): int
    {
        $count = $this->driver->prune($olderThan);
        $this->log("Pruned {$count} old completed jobs");
        return $count;
    }

    /** Pause queue processing across all requests. */
    public function pause(): void
    {
        $this->paused = true;
        $this->wire->cache->save('simplequeue_paused', 1, WireCache::expireNever);
        $this->log('Queue paused');
    }

    /** Resume queue processing. */
    public function resume(): void
    {
        $this->paused = false;
        $this->wire->cache->delete('simplequeue_paused');
        $this->log('Queue resumed');
    }

    /** Check if queue is paused (persists across requests). */
    public function isPaused(): bool
    {
        if ($this->paused) return true;
        return (bool) $this->wire->cache->get('simplequeue_paused');
    }

    // ========================================
    // Internal Helpers
    // ========================================

    protected function createDriver(): QueueDriver
    {
        $driverShort = $this->config['queue_driver'] ?? 'FileDriver';
        $class = 'SimpleWire\\Queue\\' . $driverShort;

        if (!class_exists($class)) {
            throw new \Exception("Queue driver not found: {$driverShort}");
        }

        return new $class($this->wire);
    }

    protected function initJobsDir(): void
    {
        $path = $this->wire->config->paths->site . 'jobs/';
        if (!is_dir($path)) {
            $this->wire->files->mkdir($path, true);
        }
    }

    protected function registerHooks(): void
    {
        if (!empty($this->config['queue_processOnLazyCron'])) {
            $interval = $this->config['queue_lazyCronInterval'] ?? 'everyMinute';
            $this->wire->addHook("LazyCron::{$interval}", function () {
                if ($this->deferLazyCron) return;
                $limit = filter_var($this->config['queue_jobsPerRun'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $results = $this->process($limit === false ? 10 : $limit);
                if ($results['processed'] > 0) {
                    $this->log(
                        "Processed {$results['processed']} jobs: " .
                        "{$results['succeeded']} succeeded, {$results['failed']} failed"
                    );
                }
            });
        }

        if (!empty($this->config['queue_autoPrune'])) {
            $this->wire->addHook('LazyCron::everyDay', function () {
                $olderThan = filter_var($this->config['queue_pruneAfter'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $count = $this->prune($olderThan === false ? 604800 : $olderThan);
                if ($count > 0) {
                    $this->log("Auto-pruned {$count} old completed jobs");
                }
            });
        }
    }

    protected function log(string $message): void
    {
        $this->wire->log->save('queue', $message);
    }
}
