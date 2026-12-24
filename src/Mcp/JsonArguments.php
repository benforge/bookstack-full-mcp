<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use stdClass;

/**
 * The tool arguments of the current MCP message, with each JSON object as a
 * stdClass and each JSON list as a PHP list. Laravel MCP decodes the message
 * to PHP arrays only. There, {} and [] are the same empty array, and
 * {"0": x} is the same list as [x].
 */
final class JsonArguments
{
    /**
     * @var array<array-key, mixed>
     */
    private array $members = [];

    public function read(string $message): void
    {
        $decoded = json_decode($message);
        $params = $decoded instanceof stdClass ? ($decoded->params ?? null) : null;
        $arguments = $params instanceof stdClass ? ($params->arguments ?? null) : null;

        // Laravel MCP refuses arguments that are not an object, except [].
        $this->members = $arguments instanceof stdClass ? get_object_vars($arguments) : [];
    }

    /**
     * The arguments by name.
     *
     * @return array<array-key, mixed>
     */
    public function members(): array
    {
        return $this->members;
    }
}
