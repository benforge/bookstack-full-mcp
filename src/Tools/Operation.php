<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

/**
 * One catalog entry: an MCP tool name bound to one BookStack REST route.
 */
final readonly class Operation
{
    public function __construct(
        public string $toolName,
        public string $method,
        public string $path,
        public ?Export $export = null,
        public ?PageAction $pageAction = null,
    ) {}
}
