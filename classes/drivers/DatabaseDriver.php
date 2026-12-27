<?php

declare(strict_types=1);

namespace SimpleWire\Queue;

use ProcessWire\ProcessWire;
use ProcessWire\WireDatabasePDO;

/**
 * DatabaseDriver — database-backed queue storage using WireDatabasePDO.
 *
 * Better suited for high-throughput scenarios; uses atomic SQL UPDATE for locking.
 *
 * Table: simple_queue_jobs (created automatically on first use)
 *
 * @package SimpleWire
 */
class DatabaseDriver implements QueueDriver
{
    /** @var WireDatabasePDO */
    protected $database;

    protected string $table = 'simple_queue_jobs';
    protected \PDO $connection;
    protected bool $workerLocked = false;
    protected string $lockName;
    private static array $heldConnections = [];

    public function __construct(ProcessWire $wire, bool $ensureTable = true)
    {
        $this->database = $wire->database;
        $this->connection = $this->database->pdo();
        $this->lockName = 'simplequeue.' . sha1((string) $this->connection->query('SELECT DATABASE()')->fetchColumn());
        if ($ensureTable) $this->ensureTable();
    }

    // ========================================
    // QueueDriver implementation
    // ========================================

    public function push(Job $job): bool
    {
        $d = $job->toArray();
        $json = $this->encodeData($job);
        if ($json === false || $job->status !== Job::STATUS_PENDING) return false;

        $sql = "INSERT INTO `{$this->table}`
                (id, handler, data, priority, status, attempts, max_attempts,
                 created_at, execute_at, processed_at, last_error)
                VALUES
                (:id, :handler, :data, :priority, :status, :attempts, :max_attempts,
                 :created_at, :execute_at, :processed_at, :last_error)";

        $stmt = $this->connection->prepare($sql);
        return $stmt->execute([
            ':id'           => $d['id'],
            ':handler'      => $d['handler'],
            ':data'         => $json,
            ':priority'     => $d['priority'],
            ':status'       => $d['status'],
            ':attempts'     => $d['attempts'],
            ':max_attempts' => $d['max_attempts'],
            ':created_at'   => $d['created_at'],
            ':execute_at'   => $d['execute_at'],
            ':processed_at' => $d['processed_at'],
            ':last_error'   => $d['last_error'],
        ]);
    }

    public function save(Job $job, string $fromStatus): bool
    {
        $json = $this->encodeData($job);
        if ($json === false) return false;
        $stmt = $this->connection->prepare("UPDATE `{$this->table}` SET handler=:handler,data=:data,priority=:priority,
            status=:status,attempts=:attempts,max_attempts=:max_attempts,created_at=:created_at,execute_at=:execute_at,
            processed_at=:processed_at,last_error=:last_error WHERE id=:id AND status=:from_status");
        $data = $job->toArray();
        unset($data['revision']);
        $data['data'] = $json;
        $data['from_status'] = $fromStatus;
        return $stmt->execute($data) && $stmt->rowCount() === 1;
    }

    public function acquireWorkerLock(): bool
    {
        $key = spl_object_id($this->connection) . ':' . $this->lockName;
        if ($this->workerLocked || isset(self::$heldConnections[$key])) return false;
        $stmt = $this->connection->prepare('SELECT GET_LOCK(?,0)');
        $stmt->execute([$this->lockName]);
        $this->workerLocked = (int) $stmt->fetchColumn() === 1;
        if ($this->workerLocked) self::$heldConnections[$key] = true;
        return $this->workerLocked;
    }

    public function releaseWorkerLock(): void
    {
        if (!$this->workerLocked) return;
        try { $this->connection->prepare('SELECT RELEASE_LOCK(?)')->execute([$this->lockName]); }
        finally {
            unset(self::$heldConnections[spl_object_id($this->connection) . ':' . $this->lockName]);
            $this->workerLocked = false;
        }
    }

    public function recoverProcessing(int $limit = 100): int
    {
        if (!$this->workerLocked) return 0;
        $count = 0;
        foreach ($this->getByStatus(Job::STATUS_PROCESSING, $limit) as $job) {
            $job->set('last_error', 'Previous worker ended before acknowledging this job. Delivery may have occurred.');
            $job->set('status', $job->canRetry() ? Job::STATUS_PENDING : Job::STATUS_FAILED);
            $job->set('execute_at', time());
            $job->set('processed_at', $job->status === Job::STATUS_FAILED ? time() : null);
            if ($this->save($job, Job::STATUS_PROCESSING)) $count++;
        }
        return $count;
    }

    public function next(int $limit = 1): array
    {
        if ($limit < 1) return [];
        $sql = "SELECT * FROM `{$this->table}`
                WHERE status = 'pending'
                AND execute_at <= :now
                ORDER BY
                    CASE priority
                        WHEN 'high'   THEN 3
                        WHEN 'normal' THEN 2
                        WHEN 'low'    THEN 1
                        ELSE 2
                    END DESC,
                    created_at ASC
                LIMIT :limit";

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue(':now', time(), \PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        $jobs = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $job = $this->rowToJob($row);
            if ($job) $jobs[] = $job;
        }

        return $jobs;
    }

    public function markProcessing(string $id): bool
    {
        $sql = "UPDATE `{$this->table}`
                SET status = 'processing', attempts=attempts+1, processed_at=:now
                WHERE id = :id AND status = 'pending' AND execute_at<=:ready";

            $stmt = $this->connection->prepare($sql);
            $stmt->execute([':id' => $id, ':now' => time(), ':ready' => time()]);
        return $stmt->rowCount() > 0;
    }

    public function markCompleted(string $id): bool
    {
        $sql = "UPDATE `{$this->table}`
                SET status = 'completed', processed_at = :now
                WHERE id = :id AND status='processing'";

            $stmt = $this->connection->prepare($sql);
            return $stmt->execute([':id' => $id, ':now' => time()]) && $stmt->rowCount() === 1;
    }

    public function markFailed(string $id, string $error): bool
    {
        $sql = "UPDATE `{$this->table}`
                SET status = 'failed', last_error = :error, processed_at = :now
                WHERE id = :id AND status='processing'";

            $stmt = $this->connection->prepare($sql);
            return $stmt->execute([':id' => $id, ':error' => $error, ':now' => time()]) && $stmt->rowCount() === 1;
    }

    public function get(string $id): ?Job
    {
        $stmt = $this->connection->prepare("SELECT * FROM `{$this->table}` WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $this->rowToJob($row) : null;
    }

    public function delete(string $id): bool
    {
        $stmt = $this->connection->prepare("DELETE FROM `{$this->table}` WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function getByStatus(string $status, int $limit = 100): array
    {
        return $this->listJobs($status, $limit);
    }

    /** @return array{counts: array<string, int>, jobs: list<Job>} */
    public function inspectHandler(string $handler, string $selectedStatus, int $limit): array
    {
        return ['counts' => $this->countJobs($handler), 'jobs' => $this->listJobs($selectedStatus, $limit, $handler)];
    }

    private function listJobs(string $status, int $limit, ?string $handler = null): array
    {
        if ($limit < 1) return [];
        $filter = $handler === null ? '' : ' AND BINARY handler = :handler';
        $sql = "SELECT * FROM `{$this->table}`
                WHERE status = :status{$filter}
                ORDER BY created_at DESC, id DESC
                LIMIT :limit";

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue(':status', $status, \PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        if ($handler !== null) $stmt->bindValue(':handler', $handler, \PDO::PARAM_STR);
        $stmt->execute();

        $jobs = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $job = $this->rowToJob($row);
            if ($job) $jobs[] = $job;
        }

        return $jobs;
    }

    public function stats(): array
    {
        return $this->countJobs();
    }

    /** @return array<string, int> */
    private function countJobs(?string $handler = null): array
    {
        $filter = $handler === null ? '' : ' WHERE BINARY handler = :handler';
        $sql = "SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN status = 'pending'    THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) AS processing,
                    SUM(CASE WHEN status = 'completed'  THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN status = 'failed'     THEN 1 ELSE 0 END) AS failed
                FROM `{$this->table}`{$filter}";

            $stmt = $this->connection->prepare($sql);
            $stmt->execute($handler === null ? [] : ['handler' => $handler]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return [
            'pending'    => (int) $row['pending'],
            'processing' => (int) $row['processing'],
            'completed'  => (int) $row['completed'],
            'failed'     => (int) $row['failed'],
            'total'      => (int) $row['total'],
        ];
    }

    public function clear(string $status): int
    {
        $stmt = $this->connection->prepare("DELETE FROM `{$this->table}` WHERE status = :status");
        $stmt->execute([':status' => $status]);
        return $stmt->rowCount();
    }

    public function prune(int $olderThan = 604800): int
    {
        $stmt = $this->connection->prepare(
            "DELETE FROM `{$this->table}` WHERE status = 'completed' AND processed_at < :cutoff"
        );
        $stmt->execute([':cutoff' => time() - $olderThan]);
        return $stmt->rowCount();
    }

    /** Drop the queue table (useful during module uninstall). */
    public function dropTable(): void
    {
        $this->connection->exec("DROP TABLE IF EXISTS `{$this->table}`");
    }

    // ========================================
    // Internal helpers
    // ========================================

    protected function ensureTable(): void
    {
        if ($this->connection->query("SHOW TABLES LIKE '{$this->table}'")->rowCount() === 0) {
            $this->createTable();
        }
    }

    protected function createTable(): void
    {
        $this->connection->exec("
            CREATE TABLE IF NOT EXISTS `{$this->table}` (
                `id`           VARCHAR(32)  PRIMARY KEY,
                `handler`      VARCHAR(255) NOT NULL,
                `data`         LONGTEXT,
                `priority`     VARCHAR(20)  DEFAULT 'normal',
                `status`       VARCHAR(20)  DEFAULT 'pending',
                `attempts`     INT          DEFAULT 0,
                `max_attempts` INT          DEFAULT 3,
                `created_at`   INT          NOT NULL,
                `execute_at`   INT          NOT NULL,
                `processed_at` INT          DEFAULT NULL,
                `last_error`   TEXT         DEFAULT NULL,
                INDEX `idx_status`         (`status`),
                INDEX `idx_execute_at`     (`execute_at`),
                INDEX `idx_priority`       (`priority`),
                INDEX `idx_status_execute` (`status`, `execute_at`, `priority`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    public static function upgradePayloadStorage(ProcessWire $wire): void
    {
        $connection = $wire->database->pdo();
        $stmt = $connection->prepare("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='simple_queue_jobs' AND COLUMN_NAME='data'");
        $stmt->execute();
        $type = $stmt->fetchColumn();
        if (in_array($type, ['tinytext', 'text', 'mediumtext'], true)) $connection->exec('ALTER TABLE simple_queue_jobs MODIFY data LONGTEXT NULL');
    }

    private function encodeData(Job $job): string|false
    {
        if (!$job->isValid() || strlen($job->id) > 32) return false;
        try { return json_encode($job->data, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return false; }
    }

    protected function rowToJob(array $row): ?Job
    {
        try { $payload = is_string($row['data']) ? json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR) : null; }
        catch (\JsonException) { $payload = null; }
        $job = Job::fromArray([
            'id'           => $row['id'],
            'handler'      => $row['handler'],
            'data'         => $payload,
            'priority'     => $row['priority'],
            'status'       => $row['status'],
            'attempts'     => (int) $row['attempts'],
            'max_attempts' => (int) $row['max_attempts'],
            'created_at'   => (int) $row['created_at'],
            'execute_at'   => (int) $row['execute_at'],
            'processed_at' => $row['processed_at'] !== null ? (int) $row['processed_at'] : null,
            'last_error'   => $row['last_error'],
        ]);
        if (!is_array($payload) || !$job->isValid()) {
            $stmt = $this->connection->prepare("UPDATE `{$this->table}` SET status='failed',last_error='Invalid stored job data; original payload retained',processed_at=? WHERE id=?");
            $stmt->execute([time(), $row['id']]);
            return null;
        }
        return $job;
    }
}
