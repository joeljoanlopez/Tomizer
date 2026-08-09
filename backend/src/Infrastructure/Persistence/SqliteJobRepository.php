<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Persistence;

use Tomizer\Domain\Model\Job;
use Tomizer\Domain\Model\JobKind;
use Tomizer\Domain\Model\JobStatus;
use Tomizer\Domain\Port\JobRepository;

/**
 * Cola de jobs en SQLite.
 *
 * La tabla se llama `jobs_v2` y no `jobs` a propósito: el backend anterior
 * (Python) dejó una tabla `jobs` con un esquema incompatible en el mismo
 * fichero. Usar un nombre propio en vez de migrar la existente significa que
 * volver a la versión anterior no requiere deshacer nada -- las dos tablas
 * conviven sin tocarse y el rollback es cambiar de rama y reconstruir.
 */
final class SqliteJobRepository implements JobRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public static function connect(string $path): \PDO
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0o775, true);
        }

        $pdo = new \PDO('sqlite:' . $path, options: [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        // WAL: el proceso HTTP lee la tabla mientras el worker escribe en ella.
        // Sin esto, el lector bloquearía al escritor y la UI se congelaría
        // cada vez que un job avanza.
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS jobs_v2 (
                id            TEXT PRIMARY KEY,
                kind          TEXT NOT NULL,
                status        TEXT NOT NULL,
                title         TEXT NOT NULL,
                options_json  TEXT NOT NULL,
                outputs_json  TEXT,
                error_message TEXT,
                created_at    TEXT NOT NULL,
                started_at    TEXT,
                finished_at   TEXT
            )
            SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS jobs_status_created ON jobs_v2 (status, created_at)');

        return $pdo;
    }

    public function create(JobKind $kind, string $title, array $options): Job
    {
        $job = new Job(
            id: bin2hex(random_bytes(16)),
            kind: $kind,
            status: JobStatus::Queued,
            title: $title,
            options: $options,
            createdAt: $this->now(),
        );

        $this->pdo->prepare(
            'INSERT INTO jobs_v2 (id, kind, status, title, options_json, created_at)
             VALUES (:id, :kind, :status, :title, :options, :created_at)',
        )->execute([
            'id' => $job->id,
            'kind' => $job->kind->value,
            'status' => $job->status->value,
            'title' => $job->title,
            'options' => json_encode($options, JSON_THROW_ON_ERROR),
            'created_at' => $job->createdAt,
        ]);

        return $job;
    }

    public function find(string $jobId): ?Job
    {
        $statement = $this->pdo->prepare('SELECT * FROM jobs_v2 WHERE id = :id');
        $statement->execute(['id' => $jobId]);
        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function recent(int $limit = 100): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM jobs_v2 ORDER BY created_at DESC LIMIT :limit');
        $statement->bindValue('limit', $limit, \PDO::PARAM_INT);
        $statement->execute();

        return array_map($this->hydrate(...), $statement->fetchAll());
    }

    public function nextQueued(): ?Job
    {
        $row = $this->pdo
            ->query("SELECT * FROM jobs_v2 WHERE status = 'queued' ORDER BY created_at ASC LIMIT 1")
            ?->fetch();

        return ($row === false || $row === null) ? null : $this->hydrate($row);
    }

    public function markStarted(string $jobId): void
    {
        $this->pdo
            ->prepare("UPDATE jobs_v2 SET status = 'running', started_at = :now WHERE id = :id")
            ->execute(['now' => $this->now(), 'id' => $jobId]);
    }

    public function markFinished(
        string $jobId,
        JobStatus $status,
        ?string $errorMessage = null,
        array $outputPaths = [],
    ): void {
        $this->pdo->prepare(
            'UPDATE jobs_v2
                SET status = :status, finished_at = :now, error_message = :error, outputs_json = :outputs
              WHERE id = :id',
        )->execute([
            'status' => $status->value,
            'now' => $this->now(),
            'error' => $errorMessage,
            'outputs' => json_encode($outputPaths, JSON_THROW_ON_ERROR),
            'id' => $jobId,
        ]);
    }

    public function reconcileInterrupted(): int
    {
        $statement = $this->pdo->prepare(
            "UPDATE jobs_v2
                SET status = 'failed', finished_at = :now, error_message = :message
              WHERE status = 'running'",
        );
        $statement->execute([
            'now' => $this->now(),
            'message' => 'Interrumpido por reinicio del servidor',
        ]);

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Job
    {
        return new Job(
            id: (string) $row['id'],
            kind: JobKind::from((string) $row['kind']),
            status: JobStatus::from((string) $row['status']),
            title: (string) $row['title'],
            options: json_decode((string) $row['options_json'], true) ?: [],
            createdAt: (string) $row['created_at'],
            startedAt: $row['started_at'] === null ? null : (string) $row['started_at'],
            finishedAt: $row['finished_at'] === null ? null : (string) $row['finished_at'],
            errorMessage: $row['error_message'] === null ? null : (string) $row['error_message'],
            outputPaths: json_decode((string) ($row['outputs_json'] ?? '[]'), true) ?: [],
        );
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }
}
