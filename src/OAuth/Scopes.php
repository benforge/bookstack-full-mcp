<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * The OAuth scopes of the MCP server. Write is a separate consent on top of read.
 */
final class Scopes
{
    public const string READ = 'mcp:read';

    public const string WRITE = 'mcp:write';

    public const array DESCRIPTIONS = [
        self::READ => 'Read BookStack content with your account',
        self::WRITE => 'Create and change BookStack content with your account',
    ];
}
