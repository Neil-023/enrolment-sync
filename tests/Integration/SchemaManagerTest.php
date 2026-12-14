<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Application;
use App\Config\ConnectionFactory;
use App\Config\DatabaseConfig;
use App\Schema\SchemaManager;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class SchemaManagerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $config = DatabaseConfig::fromEnvironment(getenv());
        $this->pdo = (new ConnectionFactory())->create($config);
    }

    public function testCreateSchemaIsIdempotentAndCreatesExpectedTables(): void
    {
        $manager = new SchemaManager($this->pdo);
        $manager->createSchema();
        $manager->createSchema();

        $stmt = $this->pdo->query(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
        );
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (['users', 'courses', 'enrolments', 'import_batches', 'import_staging_rows'] as $expected) {
            self::assertContains($expected, $tables);
        }
    }

    public function testEnrolmentsEnforcesRoleAndDateConstraints(): void
    {
        (new SchemaManager($this->pdo))->createSchema();

        $this->pdo->beginTransaction();

        try {
            $userId = (int) $this->pdo->query(
                "INSERT INTO users (email, first_name, last_name, source_updated_at)
                 VALUES ('schema-test@example.com', 'Jane', 'Doe', '2026-02-01T00:00:00Z')
                 RETURNING id"
            )->fetchColumn();

            $courseId = (int) $this->pdo->query(
                "INSERT INTO courses (code) VALUES ('TEST101') RETURNING id"
            )->fetchColumn();

            $this->pdo->exec('SAVEPOINT sp_invalid_role');
            try {
                $stmt = $this->pdo->prepare(
                    "INSERT INTO enrolments (user_id, course_id, role, starts_at, ends_at, status, source_updated_at)
                     VALUES (?, ?, 'admin', '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z', 'active', '2026-02-01T00:00:00Z')"
                );
                $stmt->execute([$userId, $courseId]);
                self::fail('Expected invalid role to violate CHECK constraint.');
            } catch (PDOException) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT sp_invalid_role');
            }

            $this->pdo->exec('SAVEPOINT sp_ends_before_start');
            try {
                $stmt = $this->pdo->prepare(
                    "INSERT INTO enrolments (user_id, course_id, role, starts_at, ends_at, status, source_updated_at)
                     VALUES (?, ?, 'student', '2026-04-01T00:00:00Z', '2026-03-01T00:00:00Z', 'active', '2026-02-01T00:00:00Z')"
                );
                $stmt->execute([$userId, $courseId]);
                self::fail('Expected ends_at < starts_at to violate CHECK constraint.');
            } catch (PDOException) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT sp_ends_before_start');
            }

            self::assertTrue(true);
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testCliCreateSchemaAndInvalidCommandBehaviour(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $app = new Application(
            connectionProvider: fn (): PDO => $this->pdo,
            stdout: $stdout,
            stderr: $stderr,
        );

        $okCode = $app->run(['bin/sync', 'create-schema']);
        self::assertSame(Application::EXIT_SUCCESS, $okCode);

        $badCode = $app->run(['bin/sync', 'bogus-command']);
        self::assertSame(Application::EXIT_USAGE_ERROR, $badCode);

        rewind($stderr);
        $errorOutput = stream_get_contents($stderr);
        self::assertStringContainsString('unknown command', (string) $errorOutput);

        fclose($stdout);
        fclose($stderr);
    }
}
