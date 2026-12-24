<?php

declare(strict_types=1);

use BookStack\Entities\Models\Page;
use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\ExportTransferFailed;
use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogTool;
use BookStackFullMcp\Mcp\JsonArguments;
use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\Doubles\FixedBookStackGateway;
use BookStackFullMcp\Tests\Doubles\PageStore;
use BookStackFullMcp\Tools\ToolRegistry;
use Illuminate\Container\Container;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

require_once __DIR__ . '/../../Doubles/bookstack-models.php';

const EXPORT_PAGE_ID = 7;

/**
 * Calls an export tool of the catalog for page 7, with a simulated gateway
 * and a token that grants the read scope.
 *
 * @param Closure(): GatewayResult $outcome
 */
function callExportTool(string $format, Closure $outcome): Response
{
    $response = callCatalogTool('bookstack_pages_export_' . $format, $outcome);

    if (!$response instanceof Response) {
        throw new LogicException('The export tool returned structured content.');
    }

    return $response;
}

/**
 * Calls a tool of the catalog with the ID 7, a simulated gateway and a token
 * that grants the read scope.
 *
 * @param Closure(): GatewayResult $outcome
 */
function callCatalogTool(string $toolName, Closure $outcome): Response|ResponseFactory
{
    $entry = Catalog::find($toolName) ?? throw new LogicException('No tool ' . $toolName . '.');
    $arguments = new JsonArguments();
    $arguments->read((string) json_encode(['params' => ['arguments' => ['id' => EXPORT_PAGE_ID]]]));
    $tool = new CatalogTool($entry, new ToolRegistry(new FixedBookStackGateway($outcome), $entry->operation), $arguments);

    $container = new Container();
    $container->instance('mcp.request', new Request(['id' => EXPORT_PAGE_ID]));
    $container->instance(Identity::class, new Identity(new User(), [Scopes::READ]));

    $previous = Container::getInstance();
    Container::setInstance($container);

    try {
        $response = $tool->handle();
    } finally {
        Container::setInstance($previous);
    }

    if (!$response instanceof Response && !$response instanceof ResponseFactory) {
        throw new LogicException('The tool returned no MCP response.');
    }

    return $response;
}

beforeEach(function (): void {
    PageStore::$pages = [EXPORT_PAGE_ID => new Page()];
});

afterEach(function (): void {
    PageStore::$pages = [];
});

dataset('file export formats', ['pdf', 'zip']);

dataset('incomplete file exports', [
    'accepted, not finished' => [new GatewayResult(202, '')],
    'no content' => [new GatewayResult(204, '')],
    'success without a checked body' => [new GatewayResult(200, ['status' => 'pending'])],
]);

it('gives no PDF or ZIP link when the export did not complete', function (string $format, GatewayResult $result): void {
    $response = callExportTool($format, static fn (): GatewayResult => $result);

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->not->toContain('/export/');
})->with('file export formats')->with('incomplete file exports');

it('gives the canonical link of a complete PDF or ZIP export, in text only', function (string $format): void {
    $response = callExportTool($format, static fn (): GatewayResult => new GatewayResult(200, 'complete export bytes'));

    expect($response->isError())->toBeFalse()
        ->and((string) $response->content())->toBe(
            "Open this link in a web browser that is signed in to BookStack with an account that can export the page:\n"
            . PageStore::URL . '/export/' . $format,
        );
})->with('file export formats');

it('gives no PDF or ZIP link for a draft', function (string $format): void {
    PageStore::$pages = [EXPORT_PAGE_ID => new Page(['draft' => true])];

    $response = callExportTool($format, static fn (): GatewayResult => new GatewayResult(200, 'complete export bytes'));

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toBe('BookStack has no export link for this page.');
})->with('file export formats');

it('gives the native BookStack error without a PDF or ZIP link', function (string $format): void {
    $response = callExportTool($format, static fn (): GatewayResult => new GatewayResult(403, ['error' => ['message' => 'You do not have permission.']]));

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toBe('BookStack returned HTTP 403: You do not have permission.');
})->with('file export formats');

it('gives no PDF or ZIP link when the export exceeds the limit', function (string $format): void {
    $response = callExportTool($format, static fn (): GatewayResult => throw new ExportTransferFailed('The BookStack export exceeds 1048576 bytes.'));

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toBe('The BookStack export exceeds 1048576 bytes.');
})->with('file export formats');

it('gives a text export as text', function (string $format): void {
    $response = callExportTool($format, static fn (): GatewayResult => new GatewayResult(200, 'Native export of the page.'));

    expect($response->isError())->toBeFalse()
        ->and((string) $response->content())->toBe('Native export of the page.');
})->with(['html', 'markdown', 'plaintext']);

it('gives the PDF or ZIP file of a chapter or a book in Base64, without a page link', function (string $resource, string $format, string $mimeType): void {
    $bytes = "%native {$format} export\x00\xff";
    $response = callCatalogTool('bookstack_' . $resource . '_export_' . $format, static fn (): GatewayResult => new GatewayResult(200, $bytes));

    expect($response)->toBeInstanceOf(ResponseFactory::class);
    assert($response instanceof ResponseFactory);

    expect($response->getStructuredContent())->toBe([
        'mimeType' => $mimeType,
        'size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
        'base64' => base64_encode($bytes),
    ]);

    foreach ($response->responses() as $part) {
        expect($part->isError())->toBeFalse()
            ->and((string) $part->content())->not->toContain('/export/', PageStore::URL);
    }
})->with(['chapters', 'books'])->with([
    'pdf' => ['pdf', 'application/pdf'],
    'zip' => ['zip', 'application/zip'],
]);
