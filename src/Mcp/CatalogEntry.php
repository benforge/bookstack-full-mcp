<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\Tools\Operation;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * One tool of the closed registry: its BookStack route, the scope that it
 * needs, its effect hints and its input schema.
 */
final readonly class CatalogEntry
{
    /**
     * @param Closure(JsonSchema): array<string, mixed> $schema
     */
    public function __construct(
        public Operation $operation,
        public string $title,
        public string $description,
        public string $scope,
        public bool $readOnly,
        public bool $destructive,
        public Closure $schema,
    ) {}
}
