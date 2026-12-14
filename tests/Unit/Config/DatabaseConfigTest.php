<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\DatabaseConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase
{
    public function testBuildsConfigFromDbEnvironmentVariables(): void
    {
        $config = DatabaseConfig::fromEnvironment([
            'DB_HOST' => 'db',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync_user',
            'DB_PASSWORD' => 'secret',
        ]);

        self::assertSame('pgsql:host=db;port=5432;dbname=sync', $config->dsn());
        self::assertSame('sync_user', $config->user);
        self::assertSame('secret', $config->password);
    }

    public function testBuildsConfigFromDatabaseUrl(): void
    {
        $config = DatabaseConfig::fromEnvironment([
            'DATABASE_URL' => 'postgresql://admin:p%40ss@pg.local:5433/moodle_sync',
        ]);

        self::assertSame('pgsql:host=pg.local;port=5433;dbname=moodle_sync', $config->dsn());
        self::assertSame('admin', $config->user);
        self::assertSame('p@ss', $config->password);
    }

    public function testThrowsWhenRequiredVariablesAreMissing(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DatabaseConfig::fromEnvironment([]);
    }

    public function testThrowsWhenPortIsNotNumeric(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid DB_PORT');

        DatabaseConfig::fromEnvironment([
            'DB_HOST' => 'db',
            'DB_PORT' => 'not-a-port',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
        ]);
    }
}
