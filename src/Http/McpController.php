<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Mcp\Server;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Streamable HTTP endpoint. There is no server stream, so GET and DELETE
 * answer 405, as Laravel MCP does for its web servers.
 */
final class McpController
{
    public function post(Request $request): Response
    {
        return Server::serve($request);
    }

    public function notAllowed(): Response
    {
        return response('', 405)->header('Allow', 'POST');
    }
}
