<?php

declare(strict_types=1);

namespace App\Cli;

use App\Schema\SchemaManager;
use Closure;
use PDO;
use Throwable;

final class Application
{
    public const int EXIT_SUCCESS = 0;
    public const int EXIT_RUNTIME_ERROR = 1;
    public const int EXIT_USAGE_ERROR = 2;

    /**
     * @param Closure(): PDO $connectionProvider
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private readonly Closure $connectionProvider,
        private readonly mixed $stdout,
        private readonly mixed $stderr,
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;

        if ($command === null || $command === '--help' || $command === '-h') {
            $this->writeLine($this->stdout, $this->usageText());
            return self::EXIT_SUCCESS;
        }

        if ($command === 'create-schema') {
            if (count($argv) > 2) {
                $this->writeLine($this->stderr, 'Error: create-schema does not accept additional arguments.');
                return self::EXIT_USAGE_ERROR;
            }

            return $this->handleCreateSchema();
        }

        $this->writeLine($this->stderr, sprintf('Error: unknown command "%s".', $command));
        $this->writeLine($this->stderr, $this->usageText());

        return self::EXIT_USAGE_ERROR;
    }

    private function handleCreateSchema(): int
    {
        try {
            $pdo = ($this->connectionProvider)();
            $schemaManager = new SchemaManager($pdo);
            $schemaManager->createSchema();
            $this->writeLine($this->stdout, 'Schema created successfully.');

            return self::EXIT_SUCCESS;
        } catch (Throwable $e) {
            $this->writeLine($this->stderr, sprintf('Error: %s', $e->getMessage()));

            return self::EXIT_RUNTIME_ERROR;
        }
    }

    /**
     * @param resource $stream
     */
    private function writeLine(mixed $stream, string $message): void
    {
        fwrite($stream, $message . PHP_EOL);
    }

    private function usageText(): string
    {
        return implode(PHP_EOL, [
            'Usage:',
            '  php bin/sync create-schema',
            '  php bin/sync import --file <csv> [--dry-run] [--format=json|text]',
        ]);
    }
}