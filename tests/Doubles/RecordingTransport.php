<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

use Closure;
use Laravel\Mcp\Server\Contracts\Transport;

/**
 * Keeps the messages that the server sends, so a unit test reads them without
 * the HTTP response of Laravel.
 */
final class RecordingTransport implements Transport
{
    /** @var list<string> */
    private array $sent = [];

    public function onReceive(Closure $handler): void
    {
    }

    public function run(): null
    {
        return null;
    }

    public function send(string $message): void
    {
        $this->sent[] = $message;
    }

    public function stream(Closure $stream): void
    {
        $stream();
    }

    /**
     * @return list<string>
     */
    public function sent(): array
    {
        return $this->sent;
    }
}
