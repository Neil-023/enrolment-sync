<?php

declare(strict_types=1);

namespace App\Http;

final readonly class HttpRequest
{
    /**
     * @param array<string, string> $query
     * @param array{name:string,tmp_name:string,error:int}|null $uploadedFile
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public string $rawBody = '',
        public ?array $uploadedFile = null,
    ) {
    }
}
