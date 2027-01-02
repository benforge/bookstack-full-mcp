<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

use BookStackFullMcp\BookStack\BookStackGateway;
use BookStackFullMcp\BookStack\GatewayResult;

/**
 * Accepts only the tools of its catalog and sends them to BookStack.
 */
final readonly class ToolRegistry
{
    /**
     * @var array<string, Operation>
     */
    private array $operations;

    public function __construct(
        private BookStackGateway $gateway,
        Operation ...$operations,
    ) {
        $catalog = [];

        foreach ($operations as $operation) {
            $catalog[$operation->toolName] = $operation;
        }

        $this->operations = $catalog;
    }

    public function has(string $toolName): bool
    {
        return array_key_exists($toolName, $this->operations);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @throws UnknownTool when the tool is not in the catalog
     */
    public function call(string $toolName, array $arguments): GatewayResult
    {
        $operation = $this->operations[$toolName] ?? throw UnknownTool::named($toolName);

        return $this->gateway->send($operation, $arguments);
    }
}
