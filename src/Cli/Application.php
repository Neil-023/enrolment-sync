<?php

declare(strict_types=1);

namespace App\Cli;

use App\Import\CsvRowParser;
use App\Import\ImportEngine;
use App\Import\RowNormalizer;
use App\Import\RowValidator;
use App\Schema\SchemaManager;
use Closure;
use InvalidArgumentException;
use PDO;
use Throwable;

final class Application
{
    public const int EXIT_SUCCESS = 0;
    public const int EXIT_RUNTIME_ERROR = 1;
    public const int EXIT_USAGE_ERROR = 2;

    private const int MAX_TEXT_ISSUES_DISPLAYED = 50;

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

        if ($command === 'import') {
            return $this->handleImport(array_slice($argv, 2));
        }

        $this->writeLine($this->stderr, sprintf('Error: unknown command "%s".', $command));
        $this->writeLine($this->stderr, $this->usageText());

        return self::EXIT_USAGE_ERROR;
    }

    private function handleCreateSchema(): int
    {
        try {
            $pdo = ($this->connectionProvider)();
            (new SchemaManager($pdo))->createSchema();
            $this->writeLine($this->stdout, 'Schema created successfully.');

            return self::EXIT_SUCCESS;
        } catch (Throwable $e) {
            $this->writeLine($this->stderr, sprintf('Error: %s', $e->getMessage()));

            return self::EXIT_RUNTIME_ERROR;
        }
    }

    /**
     * @param list<string> $args
     */
    private function handleImport(array $args): int
    {
        try {
            $options = $this->parseImportArgs($args);
        } catch (InvalidArgumentException $e) {
            $this->writeLine($this->stderr, sprintf('Error: %s', $e->getMessage()));
            $this->writeLine($this->stderr, $this->usageText());

            return self::EXIT_USAGE_ERROR;
        }

        try {
            $pdo = ($this->connectionProvider)();
            $engine = new ImportEngine(
                pdo: $pdo,
                parser: new CsvRowParser(),
                validator: new RowValidator(new RowNormalizer()),
            );

            if ($options['format'] === 'json') {
                $this->runJsonImport($engine, $options['file'], $options['dry_run']);
            } else {
                $this->runTextImport($engine, $options['file'], $options['dry_run']);
            }

            return self::EXIT_SUCCESS;
        } catch (Throwable $e) {
            $this->writeLine($this->stderr, sprintf('Error: %s', $e->getMessage()));

            return self::EXIT_RUNTIME_ERROR;
        }
    }

    private function runJsonImport(ImportEngine $engine, string $file, bool $dryRun): void
    {
        $started = false;
        $first = true;

        $engine->runCliImport(
            filePath: $file,
            dryRun: $dryRun,
            onRowChunk: function (array $chunk) use (&$started, &$first): void {
                if (!$started) {
                    fwrite($this->stdout, '{"rows":[');
                    $started = true;
                }

                foreach ($chunk as $row) {
                    if (!$first) {
                        fwrite($this->stdout, ',');
                    }
                    $first = false;

                    fwrite(
                        $this->stdout,
                        json_encode(
                            [
                                'line' => $row['line_number'],
                                'action' => $row['action'],
                                'reason' => $row['reason'],
                            ],
                            JSON_THROW_ON_ERROR,
                        ),
                    );
                }
            },
        );

        if (!$started) {
            fwrite($this->stdout, '{"rows":[]}' . PHP_EOL);
            return;
        }

        fwrite($this->stdout, ']}' . PHP_EOL);
    }

    private function runTextImport(ImportEngine $engine, string $file, bool $dryRun): void
    {
        $issues = [];
        $hiddenIssueCount = 0;

        $summary = $engine->runCliImport(
            filePath: $file,
            dryRun: $dryRun,
            onRowChunk: static function (array $chunk) use (&$issues, &$hiddenIssueCount): void {
                foreach ($chunk as $row) {
                    if ($row['action'] !== 'skip' && $row['action'] !== 'conflict') {
                        continue;
                    }

                    if (count($issues) < self::MAX_TEXT_ISSUES_DISPLAYED) {
                        $issues[] = $row;
                    } else {
                        $hiddenIssueCount++;
                    }
                }
            },
        );

        $mode = $dryRun ? 'DRY RUN (no database changes)' : 'APPLIED';
        $this->writeLine($this->stdout, sprintf('Import %s', $mode));
        $this->writeLine($this->stdout, sprintf('  Total rows: %d', $summary->totalRows));
        $this->writeLine($this->stdout, sprintf('  Create:     %d', $summary->created));
        $this->writeLine($this->stdout, sprintf('  Update:     %d', $summary->updated));
        $this->writeLine($this->stdout, sprintf('  Unchanged:  %d', $summary->unchanged));
        $this->writeLine($this->stdout, sprintf('  Skip:       %d', $summary->skipped));
        $this->writeLine($this->stdout, sprintf('  Conflict:   %d', $summary->conflicts));

        if ($issues !== []) {
            $this->writeLine($this->stdout, '');
            $this->writeLine($this->stdout, 'Issues:');
            foreach ($issues as $issue) {
                $detail = $issue['detail'] !== null ? sprintf(' (%s)', $issue['detail']) : '';
                $this->writeLine(
                    $this->stdout,
                    sprintf('  Line %d: [%s / %s]%s', $issue['line_number'], $issue['action'], $issue['reason'], $detail),
                );
            }

            if ($hiddenIssueCount > 0) {
                $this->writeLine(
                    $this->stdout,
                    sprintf('  ... and %d more issue(s). Use --format=json for full row output.', $hiddenIssueCount),
                );
            }
        }
    }

    /**
     * @param list<string> $args
     * @return array{file:string,dry_run:bool,format:string}
     */
    private function parseImportArgs(array $args): array
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];

            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($arg === '--file') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    throw new InvalidArgumentException('Option --file requires a path.');
                }
                if ($file !== null) {
                    throw new InvalidArgumentException('Option --file cannot be specified more than once.');
                }
                $file = $args[++$i];
                continue;
            }

            if (str_starts_with($arg, '--file=')) {
                if ($file !== null) {
                    throw new InvalidArgumentException('Option --file cannot be specified more than once.');
                }
                $value = substr($arg, strlen('--file='));
                if ($value === '') {
                    throw new InvalidArgumentException('Option --file requires a path.');
                }
                $file = $value;
                continue;
            }

            if ($arg === '--format') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    throw new InvalidArgumentException('Option --format requires "json" or "text".');
                }
                $format = $args[++$i];
                continue;
            }

            if (str_starts_with($arg, '--format=')) {
                $format = substr($arg, strlen('--format='));
                continue;
            }

            throw new InvalidArgumentException(sprintf('Unknown argument "%s".', $arg));
        }

        if ($file === null) {
            throw new InvalidArgumentException('Missing required option --file <csv>.');
        }

        if ($format !== 'json' && $format !== 'text') {
            throw new InvalidArgumentException(sprintf('Invalid --format "%s"; expected "json" or "text".', $format));
        }

        return [
            'file' => $file,
            'dry_run' => $dryRun,
            'format' => $format,
        ];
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
