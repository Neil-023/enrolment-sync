<?php

declare(strict_types=1);

namespace App\Config;

use InvalidArgumentException;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $user,
        public string $password,
    ) {
        if ($this->host === '') {
            throw new InvalidArgumentException('Database host must not be empty.');
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new InvalidArgumentException('Database port must be between 1 and 65535.');
        }

        if ($this->database === '') {
            throw new InvalidArgumentException('Database name must not be empty.');
        }

        if ($this->user === '') {
            throw new InvalidArgumentException('Database user must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $env
     */
    public static function fromEnvironment(array $env): self
    {
        $databaseUrl = self::readString($env, ['DATABASE_URL']);
        if ($databaseUrl !== null) {
            return self::fromUrl($databaseUrl);
        }

        $host = self::readString($env, ['DB_HOST', 'PGHOST']);
        $portRaw = self::readString($env, ['DB_PORT', 'PGPORT']) ?? '5432';
        $database = self::readString($env, ['DB_NAME', 'PGDATABASE']);
        $user = self::readString($env, ['DB_USER', 'PGUSER']);
        $password = null;
        foreach (['DB_PASSWORD', 'PGPASSWORD'] as $key) {
            if (array_key_exists($key, $env) && is_string($env[$key]) && $env[$key] !== '') {
                $password = $env[$key];
                break;
            }
        }
        if ($password === null) {
            throw new InvalidArgumentException('Missing required environment variable: DB_PASSWORD');
        }

        if ($host === null || $database === null || $user === null) {
            throw new InvalidArgumentException(
                'Missing required database configuration. Set DB_HOST, DB_NAME, and DB_USER (or DATABASE_URL).'
            );
        }

        if (!ctype_digit($portRaw)) {
            throw new InvalidArgumentException(sprintf('Invalid DB_PORT value: "%s".', $portRaw));
        }

        return new self(
            host: $host,
            port: (int) $portRaw,
            database: $database,
            user: $user,
            password: $password,
        );
    }

    public function dsn(): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $this->host,
            $this->port,
            $this->database,
        );
    }

    private static function fromUrl(string $url): self
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Invalid DATABASE_URL format.');
        }

        $scheme = $parts['scheme'] ?? '';
        if (!in_array($scheme, ['postgres', 'postgresql'], true)) {
            throw new InvalidArgumentException('DATABASE_URL must use postgres:// or postgresql:// scheme.');
        }

        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? 5432;
        $database = ltrim($parts['path'] ?? '', '/');
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
        $password = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';

        return new self(
            host: $host,
            port: (int) $port,
            database: $database,
            user: $user,
            password: $password,
        );
    }

    /**
     * @param array<string, mixed> $env
     * @param list<string> $keys
     */
    private static function readString(array $env, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $env)) {
                continue;
            }

            $value = trim((string) $env[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
