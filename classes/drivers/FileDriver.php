<?php

declare(strict_types=1);

namespace SimpleWire\Queue;

use ProcessWire\ProcessWire;

/**
 * FileDriver — filesystem-based queue storage.
 *
 * Zero extra dependencies; stores jobs as human-readable JSON files
 * organised into status sub-directories.
 *
 * Default storage: /site/assets/cache/SimpleWire/Queue/{pending|processing|completed|failed}/
 *
 * @package SimpleWire
 */
class FileDriver implements QueueDriver
{
    /** @var ProcessWire */
    protected $wire;

    protected string $path;
    protected $workerLock = null;

    public function __construct(ProcessWire $wire, ?string $path = null)
    {
        $this->wire = $wire;
        $this->path = $path ?? ($wire->config->paths->cache . 'SimpleWire/Queue/');
        $this->initDirs();
    }

    // ========================================
    // QueueDriver implementation
    // ========================================

    public function push(Job $job): bool
    {
        return $this->locked(function () use ($job): bool {
            if (!$job->isValid() || $job->status !== Job::STATUS_PENDING || $this->findJob($job->id)) return false;
            $job->set('revision', 1);
            return $this->writeJob($this->getFilePath($job->id, Job::STATUS_PENDING), $job);
        }, false);
    }

    public function save(Job $job, string $fromStatus): bool
    {
        return $this->locked(fn (): bool => $this->persist($job, $fromStatus), false);
    }

    public function acquireWorkerLock(): bool
    {
        if (is_resource($this->workerLock)) return false;
        $stream = @fopen($this->path . '.worker.lock', 'c');
        if ($stream === false) return false;
        if (!flock($stream, LOCK_EX | LOCK_NB)) { fclose($stream); return false; }
        $this->workerLock = $stream;
        return true;
    }

    public function releaseWorkerLock(): void
    {
        if (!is_resource($this->workerLock)) return;
        flock($this->workerLock, LOCK_UN);
        fclose($this->workerLock);
        $this->workerLock = null;
    }

    public function recoverProcessing(int $limit = 100): int
    {
        if (!is_resource($this->workerLock)) return 0;
        return $this->locked(function () use ($limit): int {
            $recovered = 0;
            foreach ($this->listJobs(Job::STATUS_PROCESSING, $limit) as $job) {
                $job->set('last_error', 'Previous worker ended before acknowledging this job. Delivery may have occurred.');
                $job->set('status', $job->canRetry() ? Job::STATUS_PENDING : Job::STATUS_FAILED);
                $job->set('execute_at', time());
                $job->set('processed_at', $job->status === Job::STATUS_FAILED ? time() : null);
                if ($this->persist($job, Job::STATUS_PROCESSING)) $recovered++;
            }
            return $recovered;
        }, 0);
    }

    public function next(int $limit = 1): array
    {
        if ($limit < 1) return [];
        return $this->locked(function () use ($limit): array {
            $jobs = [];
            foreach ($this->jobFiles(Job::STATUS_PENDING) as $file) {
                $candidate = $this->readJob($file);
                if (!$candidate) continue;
                $job = $this->findJob($candidate->id);
                if (!$job || $job->status !== Job::STATUS_PENDING || !$job->isReady()) continue;
                $jobs[] = $job;
                usort($jobs, static function (Job $first, Job $second): int {
                    return ($second->getPriorityWeight() <=> $first->getPriorityWeight())
                        ?: ($first->created_at <=> $second->created_at) ?: strcmp($first->id, $second->id);
                });
                if (count($jobs) > $limit) array_pop($jobs);
            }
            return $jobs;
        }, []);
    }

    public function markProcessing(string $id): bool
    {
        return $this->locked(function () use ($id): bool {
            $job = $this->findJob($id);
            if (!$job || $job->status !== Job::STATUS_PENDING || !$job->isReady()) return false;
            $job->set('status', Job::STATUS_PROCESSING);
            $job->set('attempts', $job->attempts + 1);
            $job->set('processed_at', time());
            return $this->persist($job, Job::STATUS_PENDING);
        }, false);
    }

    public function markCompleted(string $id): bool
    {
        return $this->locked(function () use ($id): bool {
            $job = $this->findJob($id);
            if (!$job || $job->status !== Job::STATUS_PROCESSING) return false;
            $job->set('status', Job::STATUS_COMPLETED);
            $job->set('processed_at', time());
            return $this->persist($job, Job::STATUS_PROCESSING);
        }, false);
    }

    public function markFailed(string $id, string $error): bool
    {
        return $this->locked(function () use ($id, $error): bool {
            $job = $this->findJob($id);
            if (!$job || $job->status !== Job::STATUS_PROCESSING) return false;
            $job->set('status', Job::STATUS_FAILED);
            $job->set('last_error', $error);
            $job->set('processed_at', time());
            return $this->persist($job, Job::STATUS_PROCESSING);
        }, false);
    }

    public function get(string $id): ?Job
    {
        return $this->locked(fn (): ?Job => $this->findJob($id));
    }

    public function delete(string $id): bool
    {
        if (!$this->validId($id)) return false;
        return $this->locked(function () use ($id): bool {
            $found = false;
            foreach ($this->statuses() as $status) {
                $file = $this->getFilePath($id, $status);
                if (is_file($file)) {
                    if (!unlink($file)) return false;
                    $found = true;
                }
            }
            return $found;
        }, false);
    }

    public function getByStatus(string $status, int $limit = 100): array
    {
        return $this->locked(fn (): array => $this->listJobs($status, $limit), []);
    }

    /** @return array{counts: array<string, int>, jobs: list<Job>} */
    public function inspectHandler(string $handler, string $selectedStatus, int $limit): array
    {
        $empty = ['counts' => array_fill_keys($this->statuses(), 0), 'jobs' => []];
        return $this->locked(function () use ($handler, $selectedStatus, $limit, $empty): array {
            $view = $empty;
            foreach ($this->statuses() as $status) {
                foreach ($this->currentJobs($status) as $job) {
                    if ($job->handler !== $handler) continue;
                    $view['counts'][$status]++;
                    if ($status === $selectedStatus && $limit > 0) $this->addNewestJob($view['jobs'], $job, $limit);
                }
            }
            return $view;
        }, $empty);
    }

    public function stats(): array
    {
        $empty = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0, 'total' => 0];
        return $this->locked(function () use ($empty): array {
            $stats = $empty;
            foreach ($this->statuses() as $status) {
                foreach ($this->currentJobs($status) as $job) { $stats[$status]++; $stats['total']++; }
            }
            return $stats;
        }, $empty);
    }

    public function clear(string $status): int
    {
        return $this->removeJobs($status);
    }

    public function prune(int $olderThan = 604800): int
    {
        return $this->removeJobs(Job::STATUS_COMPLETED, time() - max(0, $olderThan));
    }

    // ========================================
    // Internal helpers
    // ========================================

    protected function initDirs(): void
    {
        foreach (['pending', 'processing', 'completed', 'failed', 'quarantine'] as $dir) {
            $full = $this->path . $dir;
            if (!is_dir($full)) {
                $this->wire->files->mkdir($full, true);
            }
        }
    }

    protected function getFilePath(string $id, string $status): string
    {
        return $this->path . $status . '/' . $id . '.json';
    }

    private function statuses(): array { return [Job::STATUS_COMPLETED, Job::STATUS_FAILED, Job::STATUS_PENDING, Job::STATUS_PROCESSING]; }

    private function validId(string $id): bool { return (bool) preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}$/D', $id); }

    private function locked(callable $callback, mixed $failure = null): mixed
    {
        $stream = @fopen($this->path . '.queue.lock', 'c');
        if ($stream === false) return $failure;
        try {
            if (!flock($stream, LOCK_EX)) return $failure;
            return $callback();
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }
    }

    private function jobFiles(string $status): \Generator
    {
        if (!in_array($status, $this->statuses(), true)) return;
        foreach (new \DirectoryIterator($this->path . $status) as $entry) {
            if ($entry->isFile() && !$entry->isLink() && $entry->getExtension() === 'json') yield $entry->getPathname();
        }
    }

    private function findJob(string $id): ?Job
    {
        if (!$this->validId($id)) return null;
        $latest = null;
        foreach ($this->statuses() as $status) {
            $job = $this->readJob($this->getFilePath($id, $status));
            if ($job && ($latest === null || $job->revision > $latest->revision)) $latest = $job;
        }
        return $latest;
    }

    private function persist(Job $job, string $fromStatus): bool
    {
        if (!$job->isValid()) return false;
        $current = $this->findJob($job->id);
        if (!$current || $current->status !== $fromStatus || $current->revision !== $job->revision) return false;
        $job->set('revision', $current->revision + 1);
        if (!$this->writeJob($this->getFilePath($job->id, $job->status), $job)) return false;
        foreach ($this->statuses() as $status) {
            if ($status === $job->status) continue;
            $file = $this->getFilePath($job->id, $status);
            if (is_file($file) && !@unlink($file)) $this->wire->log->save('queue', '[storage] Retained an obsolete copy of job ' . $job->id);
        }
        return true;
    }

    private function listJobs(string $status, int $limit): array
    {
        if ($limit < 1) return [];
        $jobs = [];
        foreach ($this->currentJobs($status) as $job) $this->addNewestJob($jobs, $job, $limit);
        return $jobs;
    }

    /** @return \Generator<int, Job> */
    private function currentJobs(string $status): \Generator
    {
        foreach ($this->jobFiles($status) as $file) {
            $candidate = $this->readJob($file);
            $job = $candidate ? $this->findJob($candidate->id) : null;
            if ($job && $job->status === $status) yield $job;
        }
    }

    /** @param list<Job> $jobs */
    private function addNewestJob(array &$jobs, Job $job, int $limit): void
    {
        $jobs[] = $job;
        usort($jobs, static fn (Job $first, Job $second): int => ($second->created_at <=> $first->created_at) ?: strcmp($second->id, $first->id));
        if (count($jobs) > $limit) array_pop($jobs);
    }

    private function removeJobs(string $status, ?int $cutoff = null): int
    {
        return $this->locked(function () use ($status, $cutoff): int {
            $count = 0;
            foreach ($this->jobFiles($status) as $file) {
                $candidate = $this->readJob($file);
                $job = $candidate ? $this->findJob($candidate->id) : null;
                if (!$job || $job->status !== $status || ($cutoff !== null && ($job->processed_at ?? filemtime($file)) >= $cutoff)) continue;
                $removed = true;
                foreach ($this->statuses() as $location) {
                    $copy = $this->getFilePath($job->id, $location);
                    if (is_file($copy) && !unlink($copy)) $removed = false;
                }
                if ($removed) $count++;
            }
            return $count;
        }, 0);
    }

    protected function writeJob(string $file, Job $job): bool
    {
        $temporary = null;
        $stream = null;
        try {
            if (!$job->isValid()) return false;
            $json = json_encode($job->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $temporary = dirname($file) . '/.write-' . bin2hex(random_bytes(12)) . '.tmp';
            $stream = @fopen($temporary, 'xb');
            if ($stream === false) return false;
            $written = 0;
            $length = strlen($json);
            while ($written < $length) {
                $bytes = fwrite($stream, substr($json, $written));
                if ($bytes === false || $bytes === 0) return false;
                $written += $bytes;
            }
            if (!fflush($stream) || (function_exists('fsync') && !fsync($stream))) return false;
            fclose($stream);
            $stream = null;
            return @rename($temporary, $file);
        } catch (\Throwable $error) {
            $this->wire->log->save('queue', '[storage] Could not write job: ' . $error->getMessage());
            return false;
        } finally {
            if (is_resource($stream)) fclose($stream);
            if ($temporary !== null && is_file($temporary)) unlink($temporary);
        }
    }

    protected function readJob(string $file): ?Job
    {
        if (!file_exists($file)) return null;

        try {
            $json = file_get_contents($file);
            if ($json === false) return null;
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data)) throw new \UnexpectedValueException('Job must be a JSON object');
            $job = Job::fromArray($data);
            if (!$job->isValid() || $job->id !== pathinfo($file, PATHINFO_FILENAME)) throw new \UnexpectedValueException('Invalid job fields');
            if ($job->revision === 0) {
                $status = basename(dirname($file));
                $job->set('status', $status);
                if ($status !== Job::STATUS_PENDING) $job->set('attempts', $job->attempts + 1);
            }
            return $job;
        } catch (\Throwable $error) {
            $target = $this->path . 'quarantine/' . basename($file, '.json') . '-' . bin2hex(random_bytes(6)) . '.json';
            if (is_file($file)) @rename($file, $target);
            $this->wire->log->save('queue', '[storage] Invalid queue file ' . basename($file) . ': ' . $error->getMessage());
            return null;
        }
    }
}
