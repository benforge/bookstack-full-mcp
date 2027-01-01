<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

use BookStackFullMcp\BookStack\BookStackGateway;
use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\Tools\Operation;
use Closure;

/**
 * Gives the same BookStack outcome to each call, without BookStack.
 */
final readonly class FixedBookStackGateway implements BookStackGateway
{
    /**
     * @param Closure(): GatewayResult $outcome returns the result or throws the failure
     */
    public function __construct(private Closure $outcome)
    {
    }

    public function send(Operation $operation, array $arguments): GatewayResult
    {
        return ($this->outcome)();
    }
}
