<?php

declare(strict_types=1);

namespace App\Http;

use Closure;

final readonly class HttpResponse
{
    /**
     * @param array<string, string> $headers
     * @param (Closure(resource): void)|null $streamWriter
     */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $body = '',
        public ?Closure $streamWriter = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function json(int $statusCode, array $payload): self
    {
        return new self(
            statusCode: $statusCode,
            headers: ['Content-Type' => 'application/json; charset=utf-8'],
            body: json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param Closure(resource): void $writer
     */
    public static function csvStream(string $filename, Closure $writer): self
    {
        return new self(
            statusCode: 200,
            headers: [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            ],
            streamWriter: $writer,
        );
    }

    public static function noContent(): self
    {
        return new self(statusCode: 204, headers: []);
    }
}
