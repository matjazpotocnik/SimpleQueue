<?php

declare(strict_types=1);

namespace SimpleWire\Queue;

/**
 * Job — represents a single job in the queue with all its metadata.
 *
 * Plain PHP data class: no ProcessWire dependency, no DI required.
 *
 * @package SimpleWire
 */
class Job
{
    const STATUS_PENDING    = 'pending';
    const STATUS_PROCESSING = 'processing';
    const STATUS_COMPLETED  = 'completed';
    const STATUS_FAILED     = 'failed';

    const PRIORITY_LOW    = 'low';
    const PRIORITY_NORMAL = 'normal';
    const PRIORITY_HIGH   = 'high';

    protected array $data = [];

    public function __construct(array $data = [])
    {
        $this->data = [
            'revision'     => $data['revision'] ?? 0,
            'id'           => $data['id']           ?? $this->generateId(),
            'handler'      => $data['handler']       ?? null,
            'data'         => $data['data']          ?? [],
            'priority'     => $data['priority']      ?? self::PRIORITY_NORMAL,
            'status'       => $data['status']        ?? self::STATUS_PENDING,
            'attempts'     => $data['attempts']      ?? 0,
            'max_attempts' => $data['max_attempts']  ?? 3,
            'created_at'   => $data['created_at']    ?? time(),
            'execute_at'   => $data['execute_at']    ?? time(),
            'processed_at' => $data['processed_at']  ?? null,
            'last_error'   => $data['last_error']    ?? null,
        ];
    }

    // ========================================
    // Property access
    // ========================================

    public function __get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function __isset(string $key): bool
    {
        return isset($this->data[$key]);
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    // ========================================
    // Computed helpers
    // ========================================

    /** Numeric priority weight for sorting (high=3, normal=2, low=1). */
    public function getPriorityWeight(): int
    {
        return match ($this->data['priority']) {
            self::PRIORITY_HIGH   => 3,
            self::PRIORITY_NORMAL => 2,
            self::PRIORITY_LOW    => 1,
            default               => 2,
        };
    }

    /** Check if the job is ready to execute (execute_at <= now). */
    public function isReady(): bool
    {
        return ($this->data['execute_at'] ?? 0) <= time();
    }

    /** Check if the job can be retried (attempts < max_attempts). */
    public function canRetry(): bool
    {
        return ($this->data['attempts'] ?? 0) < ($this->data['max_attempts'] ?? 3);
    }

    /** Increment the attempt counter. */
    public function incrementAttempts(): void
    {
        $this->data['attempts'] = ($this->data['attempts'] ?? 0) + 1;
    }

    /** True if scheduled for a future time. */
    public function isDelayed(): bool
    {
        return ($this->data['execute_at'] ?? 0) > time();
    }

    /** Seconds remaining until execution (0 if not delayed). */
    public function getDelay(): int
    {
        return max(0, ($this->data['execute_at'] ?? 0) - time());
    }

    /** Age in seconds since creation. */
    public function getAge(): int
    {
        return time() - ($this->data['created_at'] ?? time());
    }

    public function getStatusLabel(): string
    {
        return ucfirst($this->data['status'] ?? '');
    }

    public function getPriorityLabel(): string
    {
        return ucfirst($this->data['priority'] ?? '');
    }

    // ========================================
    // Serialisation
    // ========================================

    public function toArray(): array
    {
        return $this->data;
    }

    public function isValid(): bool
    {
        if (!is_string($this->id) || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}$/D', $this->id)) return false;
        if (!is_string($this->handler) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $this->handler)) return false;
        if (!is_array($this->data['data'])) return false;
        if (!in_array($this->priority, [self::PRIORITY_HIGH, self::PRIORITY_NORMAL, self::PRIORITY_LOW], true)) return false;
        if (!in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_COMPLETED, self::STATUS_FAILED], true)) return false;
        foreach (['attempts', 'created_at', 'execute_at', 'revision'] as $key) {
            if (!is_int($this->data[$key]) || $this->data[$key] < 0) return false;
        }
        return is_int($this->max_attempts) && $this->max_attempts > 0
            && ($this->processed_at === null || (is_int($this->processed_at) && $this->processed_at >= 0))
            && ($this->last_error === null || is_string($this->last_error));
    }

    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    // ========================================
    // Internal
    // ========================================

    protected function generateId(): string
    {
        return uniqid('job_', true);
    }
}
