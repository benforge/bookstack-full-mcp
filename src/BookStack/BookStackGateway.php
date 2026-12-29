<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStackFullMcp\Tools\Operation;

/**
 * Sends a catalog operation to BookStack.
 */
interface BookStackGateway
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function send(Operation $operation, array $arguments): GatewayResult;
}
