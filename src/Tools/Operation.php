<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

/**
 * One catalog entry: an MCP tool name bound to one BookStack REST route, or
 * to an account lookup without a REST route. The path of a lookup gives only
 * its tool family.
 */
final readonly class Operation
{
    public function __construct(
        public string $toolName,
        public string $method,
        public string $path,
        public ?Export $export = null,
        public ?PageAction $pageAction = null,
        public ?AccountLookup $accountLookup = null,
    ) {
    }
}
