<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

use BookStackFullMcp\BookStack\BookStackGateway;
use BookStackFullMcp\Tools\Operation;

/**
 * Records each call instead of sending it to BookStack.
 */
final class RecordingBookStackGateway implements BookStackGateway
{
    /**
     * @var list<array{Operation, array<string, mixed>}>
     */
    public array $calls = [];

    public function send(Operation $operation, array $arguments): mixed
    {
        $this->calls[] = [$operation, $arguments];

        return null;
    }
}
