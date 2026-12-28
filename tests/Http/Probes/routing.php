<?php

declare(strict_types=1);

use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\FileUpload;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Tools\Export;
use BookStackFullMcp\Tools\ExportFamily;
use BookStackFullMcp\Tools\ExportFormat;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Request as RequestFacade;
use Symfony\Component\HttpFoundation\StreamedResponse;

require_once __DIR__ . '/../bin/host.php';

$app = loadBookStackFixture(httpFixtureArgument(1));
$outer = Request::create('/probe', server: ['REMOTE_ADDR' => '192.0.2.41']);
$app->instance('request', $outer);
$app->make(Kernel::class)->bootstrap();
$user = User::query()->findOrFail((int) httpFixtureArgument(2));
$app->instance(Identity::class, new Identity($user, ['mcp:read', 'mcp:write']));
$router = $app->make(Router::class);
$gateway = $app->make(RoutingGateway::class);
$router->get('probe', static fn (): string => 'outer');
$router->dispatch($outer);
RequestFacade::getFacadeRoot();

// PHP turns numeric keys into integers. Neither entry must shadow the container bindings.
$router->middlewareGroup('101', []);
$router->aliasMiddleware('102', '101');
foreach (['101', '102'] as $name) {
    $app->instance($name, static function (Request $request, Closure $next) use ($name): mixed {
        $request->attributes->set($name, true);

        return $next($request);
    });
}

$path = 'probe/{page_id}';
$router->get('api/' . $path, static fn (Request $request): array => [
    'uri' => $request->getRequestUri(),
    'query' => $request->query->all(),
    'accept' => $request->header('Accept'),
    'address' => $request->ip(),
    'facade' => RequestFacade::getFacadeRoot() === $request,
    'middleware' => [$request->attributes->get('101'), $request->attributes->get('102')],
])->middleware(['101', '102']);
$router->post('api/probe', static fn (Request $request): array => [
    'query' => $request->query->all(),
    'body' => $request->json()->all(),
    'file' => $request->hasFile('file'),
]);
$router->get('api/stream', static fn (): StreamedResponse => new StreamedResponse(static fn (): null => null));
$router->getRoutes()->refreshNameLookups();

// Both "page" and "id" are query fields. Only "page_id" fills the placeholder.
$read = $gateway->send(new Operation('read', 'GET', $path), ['id' => 3, 'page' => 2, 'page_id' => 42]);
$restored = RequestFacade::getFacadeRoot() === $outer;
$write = $gateway->send(new Operation('write', 'POST', 'probe'), [
    'name' => ' Report ',
    'file' => FileUpload::fromArgument(['name' => 'report.txt', 'content_base64' => base64_encode('report')]),
]);
$stream = $gateway->send(new Operation('stream', 'GET', 'stream'), []);

$export = new Export(ExportFamily::Page, ExportFormat::PlainText);
$page = $gateway->send($export->operation(), ['id' => (int) httpFixtureArgument(3)]);

echo json_encode([
    'read' => $read->data,
    'restored' => $restored,
    'write' => $write->data,
    'stream' => $stream->data,
    'exportStatus' => $page->status,
], JSON_THROW_ON_ERROR);
