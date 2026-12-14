<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Application;
use App\Config\ConnectionFactory;
use App\Config\DatabaseConfig;
use App\Schema\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $config = DatabaseConfig::fromEnvironment(getenv());
        $this->pdo = (new ConnectionFactory())->create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->truncateAllTables();
    }

    protected function tearDown(): void
    {
        $this->truncateAllTables();
    }

    public function testDryRunJsonOnSampleCsvMatchesContractAndLeavesDatabaseEmpty(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        [$exitCode, $stdout, $stderr] = $this->runCli([
            'bin/sync',
            'import',
            '--file',
            $samplePath,
            '--dry-run',
            '--format=json',
        ]);

        self::assertSame(Application::EXIT_SUCCESS, $exitCode, $stderr);
        self::assertSame('', $stderr);

        /** @var array{rows: list<array{line:int,action:string,reason:string}>} $decoded */
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('rows', $decoded);
        self::assertCount(36, $decoded['rows']);

        $byLine = [];
        foreach ($decoded['rows'] as $row) {
            self::assertSame(['line', 'action', 'reason'], array_keys($row));
            $byLine[$row['line']] = $row;
        }

        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $byLine[1]);
        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $byLine[5]);
        self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $byLine[10]);
        self::assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $byLine[15]);
        self::assertSame(['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $byLine[16]);

        // Dry run must leave every persistent table completely untouched.
        foreach (['users', 'courses', 'enrolments', 'import_batches', 'import_staging_rows'] as $table) {
            self::assertSame(0, $this->countRows($table), "Expected {$table} to remain empty after dry-run.");
        }
    }

    public function testIntraFileDuplicatesStaleSourceAndInvalidRowsExcludedFromConflicts(): void
    {
        $csv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            // Line 1: first valid occurrence (wins)
            'dup@example.com,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T08:00:00',
            // Line 2: same email/course/role, older source_updated_at -> stale_source
            'DUP@EXAMPLE.COM,Jane,Doe,cs101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-10T08:00:00',
            // Line 3: same email/course/role, newer source_updated_at -> duplicate_in_file (first wins)
            'dup@example.com,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-20T08:00:00',
            // Line 4: valid teacher
            'clean@example.com,Aroha,Smith,BIO150,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T08:00:00',
            // Line 5: different role for same email/course, BUT invalid date -> must NOT trigger role_conflict_in_file
            'clean@example.com,Aroha,Smith,BIO150,student,not-a-date,2026-11-11T17:00:00,active,2026-02-15T08:00:00',
        ]) . "\n";

        $file = $this->writeTempCsv($csv);

        try {
            [$exitCode, $stdout, $stderr] = $this->runCli([
                'bin/sync',
                'import',
                '--file=' . $file,
                '--dry-run',
                '--format=json',
            ]);

            self::assertSame(Application::EXIT_SUCCESS, $exitCode, $stderr);

            /** @var array{rows: list<array{line:int,action:string,reason:string}>} $decoded */
            $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $decoded['rows'][0]);
            self::assertSame(['line' => 2, 'action' => 'skip', 'reason' => 'stale_source'], $decoded['rows'][1]);
            self::assertSame(['line' => 3, 'action' => 'skip', 'reason' => 'duplicate_in_file'], $decoded['rows'][2]);
            self::assertSame(['line' => 4, 'action' => 'create', 'reason' => 'ok'], $decoded['rows'][3]);
            self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'bad_date'], $decoded['rows'][4]);
        } finally {
            @unlink($file);
        }
    }

    public function testApplyIdempotencyStaleProtectionAndUpdates(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        // Run 1: Apply sample file -> 32 enrolments created, stored in UTC.
        [$code1, $out1, $err1] = $this->runCli(['bin/sync', 'import', '--file', $samplePath, '--format=json']);
        self::assertSame(Application::EXIT_SUCCESS, $code1, $err1);
        self::assertSame(32, $this->countRows('enrolments'));

        $storedStart = (string) $this->pdo->query(
            "SELECT to_char(e.starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')
             FROM enrolments e
             JOIN users u ON u.id = e.user_id
             WHERE u.email = 'user1@example.com'"
        )->fetchColumn();
        // 2026-03-11T09:00:00 Pacific/Auckland (NZDT +13:00) -> 2026-03-10T20:00:00Z
        self::assertSame('2026-03-10T20:00:00Z', $storedStart);

        $beforeUpdatedAt = (string) $this->pdo->query(
            "SELECT e.updated_at FROM enrolments e JOIN users u ON u.id = e.user_id WHERE u.email = 'user1@example.com'"
        )->fetchColumn();

        // Run 2: Re-import identical file -> every valid row must be unchanged, updated_at untouched.
        [$code2, $out2, $err2] = $this->runCli(['bin/sync', 'import', '--file', $samplePath, '--format=json']);
        self::assertSame(Application::EXIT_SUCCESS, $code2, $err2);

        /** @var array{rows: list<array{line:int,action:string,reason:string}>} $run2 */
        $run2 = json_decode($out2, true, 512, JSON_THROW_ON_ERROR);
        $unchangedCount = count(array_filter($run2['rows'], static fn (array $r): bool => $r['action'] === 'unchanged'));
        self::assertSame(32, $unchangedCount);

        $afterUpdatedAt = (string) $this->pdo->query(
            "SELECT e.updated_at FROM enrolments e JOIN users u ON u.id = e.user_id WHERE u.email = 'user1@example.com'"
        )->fetchColumn();
        self::assertSame($beforeUpdatedAt, $afterUpdatedAt);

        // Run 3: Stale update (older source_updated_at) must be skipped; newer update must apply.
        $deltaCsv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            // Older than 2026-02-11T08:00:00 -> skip/stale_source
            'user1@example.com,Old,Name,PHY210,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-01-01T08:00:00',
            // Newer than 2026-02-27T08:00:00 -> update/ok
            'user2@example.com,Omar,Updated,BIO150,teacher,2026-03-27T09:00:00,2026-11-27T17:00:00,suspended,2026-04-01T08:00:00',
        ]) . "\n";

        $deltaFile = $this->writeTempCsv($deltaCsv);

        try {
            [$code3, $out3, $err3] = $this->runCli(['bin/sync', 'import', '--file', $deltaFile, '--format=json']);
            self::assertSame(Application::EXIT_SUCCESS, $code3, $err3);

            /** @var array{rows: list<array{line:int,action:string,reason:string}>} $run3 */
            $run3 = json_decode($out3, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['line' => 1, 'action' => 'skip', 'reason' => 'stale_source'], $run3['rows'][0]);
            self::assertSame(['line' => 2, 'action' => 'update', 'reason' => 'ok'], $run3['rows'][1]);

            $user1Role = (string) $this->pdo->query(
                "SELECT e.role FROM enrolments e JOIN users u ON u.id = e.user_id WHERE u.email = 'user1@example.com'"
            )->fetchColumn();
            self::assertSame('student', $user1Role);

            $user2Row = $this->pdo->query(
                "SELECT u.last_name, e.role, e.status FROM enrolments e JOIN users u ON u.id = e.user_id WHERE u.email = 'user2@example.com'"
            )->fetch();
            self::assertSame('Updated', $user2Row['last_name']);
            self::assertSame('teacher', $user2Row['role']);
            self::assertSame('suspended', $user2Row['status']);
        } finally {
            @unlink($deltaFile);
        }
    }

    public function testConcurrentCliImportsDoNotCorruptDataAndNewerWins(): void
    {
        $olderRows = ['email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at'];
        $newerRows = ['email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at'];

        for ($i = 1; $i <= 200; $i++) {
            $olderRows[] = sprintf(
                'concurrent%d@example.com,User%d,Old,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-01T08:00:00',
                $i,
                $i,
            );
            $newerRows[] = sprintf(
                'concurrent%d@example.com,User%d,New,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-20T08:00:00',
                $i,
                $i,
            );
        }

        $olderFile = $this->writeTempCsv(implode("\n", $olderRows) . "\n");
        $newerFile = $this->writeTempCsv(implode("\n", $newerRows) . "\n");
        $binSync = dirname(__DIR__, 2) . '/bin/sync';

        try {
            $descriptors = [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $p1 = proc_open(['php', $binSync, 'import', '--file', $olderFile, '--format=text'], $descriptors, $pipes1);
            $p2 = proc_open(['php', $binSync, 'import', '--file', $newerFile, '--format=text'], $descriptors, $pipes2);

            self::assertIsResource($p1);
            self::assertIsResource($p2);

            $err1 = stream_get_contents($pipes1[2]);
            $err2 = stream_get_contents($pipes2[2]);
            fclose($pipes1[1]);
            fclose($pipes1[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);

            $exit1 = proc_close($p1);
            $exit2 = proc_close($p2);

            self::assertSame(0, $exit1, (string) $err1);
            self::assertSame(0, $exit2, (string) $err2);
            self::assertSame(200, $this->countRows('enrolments'));

            $teacherCount = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM enrolments WHERE role = 'teacher' AND status = 'suspended'"
            )->fetchColumn();
            self::assertSame(200, $teacherCount);
        } finally {
            @unlink($olderFile);
            @unlink($newerFile);
        }
    }

    public function testCliRejectsInvalidArgumentsAndMissingFilesGracefully(): void
    {
        [$code1, , $err1] = $this->runCli(['bin/sync', 'import']);
        self::assertSame(Application::EXIT_USAGE_ERROR, $code1);
        self::assertStringContainsString('--file', $err1);

        [$code2, , $err2] = $this->runCli(['bin/sync', 'import', '--file', '/does/not/exist.csv', '--format=xml']);
        self::assertSame(Application::EXIT_USAGE_ERROR, $code2);
        self::assertStringContainsString('Invalid --format', $err2);

        [$code3, , $err3] = $this->runCli(['bin/sync', 'import', '--file', '/does/not/exist.csv', '--format=json']);
        self::assertSame(Application::EXIT_RUNTIME_ERROR, $code3);
        self::assertStringContainsString('does not exist', $err3);
    }

    /**
     * @param list<string> $argv
     * @return array{0:int,1:string,2:string}
     */

    public function testMultiCourseUserApplyMatchesPreviewWhenNewerRowIsUnchanged(): void
    {
        // Seed user at T1 in CS101 and at T3 in MATH200 with first_name='Old'.
        $seedCsv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'multi@example.com,Old,Name,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-01T08:00:00',
            'multi@example.com,Old,Name,MATH200,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-01T08:00:00',
        ]) . "\n";

        $seedFile = $this->writeTempCsv($seedCsv);

        // Next CSV: CS101 updated at T2 with older name 'NameA', while MATH200 at T3 is unchanged with 'Old'.
        // Preview predicts CS101 updates status only (not name); apply must NOT overwrite first_name with 'NameA'.
        $nextCsv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'multi@example.com,NameA,Name,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-10T08:00:00',
            'multi@example.com,Old,Name,MATH200,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-20T08:00:00',
        ]) . "\n";

        $nextFile = $this->writeTempCsv($nextCsv);

        try {
            [$seedCode, , $seedErr] = $this->runCli(['bin/sync', 'import', '--file', $seedFile, '--format=json']);
            self::assertSame(Application::EXIT_SUCCESS, $seedCode, $seedErr);

            [$applyCode, $applyOut, $applyErr] = $this->runCli(['bin/sync', 'import', '--file', $nextFile, '--format=json']);
            self::assertSame(Application::EXIT_SUCCESS, $applyCode, $applyErr);

            /** @var array{rows: list<array{line:int,action:string,reason:string}>} $decoded */
            $decoded = json_decode($applyOut, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('update', $decoded['rows'][0]['action']);
            self::assertSame('unchanged', $decoded['rows'][1]['action']);

            $firstName = (string) $this->pdo->query(
                "SELECT first_name FROM users WHERE email = 'multi@example.com'"
            )->fetchColumn();
            self::assertSame('Old', $firstName);
        } finally {
            @unlink($seedFile);
            @unlink($nextFile);
        }
    }

    public function testDbStaleRowDoesNotBlockValidNameUpdateOnAnotherCourse(): void
    {
        // Seed CS101 at T1 and MATH200 at T5 (newer).
        $seedCsv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'multi2@example.com,Old,Name,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-01T08:00:00',
            'multi2@example.com,Old,Name,MATH200,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-25T08:00:00',
        ]) . "\n";

        // Move users.source_updated_at back to T1 to simulate user name older than CS101's T2 update
        // while MATH200's enrolment sits at T5.
        $nextCsv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'multi2@example.com,NewName,Name,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-10T08:00:00',
            'multi2@example.com,StaleName,Name,MATH200,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T08:00:00',
        ]) . "\n";

        $seedFile = $this->writeTempCsv($seedCsv);
        $nextFile = $this->writeTempCsv($nextCsv);

        try {
            [$seedCode, , $seedErr] = $this->runCli(['bin/sync', 'import', '--file', $seedFile, '--format=json']);
            self::assertSame(Application::EXIT_SUCCESS, $seedCode, $seedErr);

            $this->pdo->exec(
                "UPDATE users SET source_updated_at = '2026-01-31T19:00:00Z' WHERE email = 'multi2@example.com'"
            );

            [$applyCode, $applyOut, $applyErr] = $this->runCli(['bin/sync', 'import', '--file', $nextFile, '--format=json']);
            self::assertSame(Application::EXIT_SUCCESS, $applyCode, $applyErr);

            /** @var array{rows: list<array{line:int,action:string,reason:string}>} $decoded */
            $decoded = json_decode($applyOut, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['line' => 1, 'action' => 'update', 'reason' => 'ok'], $decoded['rows'][0]);
            self::assertSame(['line' => 2, 'action' => 'skip', 'reason' => 'stale_source'], $decoded['rows'][1]);

            $firstName = (string) $this->pdo->query(
                "SELECT first_name FROM users WHERE email = 'multi2@example.com'"
            )->fetchColumn();
            self::assertSame('NewName', $firstName);
        } finally {
            @unlink($seedFile);
            @unlink($nextFile);
        }
    }


    private function runCli(array $argv): array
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

        $exitCode = $app->run($argv);
        rewind($stdout);
        rewind($stderr);
        $out = (string) stream_get_contents($stdout);
        $err = (string) stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);

        return [$exitCode, $out, $err];
    }

    private function writeTempCsv(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'enrol_test_');
        self::assertIsString($file);
        file_put_contents($file, $contents);

        return $file;
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    private function truncateAllTables(): void
    {
        $this->pdo->exec('TRUNCATE TABLE import_staging_rows, import_batches, enrolments, users, courses RESTART IDENTITY CASCADE');
    }
}
