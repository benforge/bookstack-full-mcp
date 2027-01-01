<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\Tools\Operation;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * One tool of the closed registry: its BookStack route, the scope that it
 * needs, its effect hints, its input schema and its file arguments.
 */
final readonly class CatalogEntry
{
    /**
     * @param Closure(JsonSchema): array<string, mixed> $schema
     * @param list<string> $uploads the arguments that give a file in base64
     */
    public function __construct(
        public Operation $operation,
        public string $title,
        public string $description,
        public string $scope,
        public bool $readOnly,
        public bool $destructive,
        public Closure $schema,
        public array $uploads = [],
    ) {
    }
}
