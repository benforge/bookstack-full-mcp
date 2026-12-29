<?php

declare(strict_types=1);

use BookStack\Uploads\ImageResizer;
use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\CoverImage;
use BookStackFullMcp\BookStack\FileTransferFailed;
use BookStackFullMcp\BookStack\FileUpload;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../bin/host.php';

$app = loadBookStackFixture(httpFixtureArgument(1));
$outer = Request::create('/probe');
$app->instance('request', $outer);
$app->make(Kernel::class)->bootstrap();

// The check discards the resized bytes. Record the settings and run the native decoder.
final class CoverResizer extends ImageResizer
{
    /** @var list<array{?int, ?int, bool}> */
    public array $settings = [];

    public function resizeImageData(string $imageData, ?int $width, ?int $height, bool $keepRatio, ?string $format = null): string
    {
        $this->settings[] = [$width, $height, $keepRatio];

        return parent::resizeImageData($imageData, $width, $height, $keepRatio, $format);
    }
}

$resizer = $app->make(CoverResizer::class);
$app->instance(ImageResizer::class, $resizer);
$router = $app->make(Router::class);
$router->get('probe', static fn (): string => 'outer');
$router->dispatch($outer);
$id = httpFixtureArgument(4);
$image = FileUpload::fromArgument(['name' => 'cover.png', 'content_base64' => base64_encode('unreadable')]);

// Give the importer both book rights and neither shelf right for this transaction only.
DB::beginTransaction();
try {
    DB::table('permission_role')->insert([
        'role_id' => (int) httpFixtureArgument(3),
        'permission_id' => DB::table('role_permissions')->where('name', 'book-update-all')->value('id'),
    ]);
    $user = User::query()->findOrFail((int) httpFixtureArgument(2));
    $app->instance(Identity::class, new Identity($user, ['mcp:read', 'mcp:write']));

    // Laravel has already cached the native middleware on the route that the gateway copies.
    $router->getRoutes()->match(Request::create('/api/books/' . $id, 'PUT'))->gatherMiddleware();
    $update = new Operation('update', 'PUT', 'books/{id}');
    try {
        $app->make(RoutingGateway::class)->send($update, ['id' => $id, 'image' => $image]);
        $refusal = null;
    } catch (FileTransferFailed $error) {
        $refusal = $error->getMessage();
    }

    Auth::setUser($user);
    $check = CoverImage::check($app, new Operation('create', 'POST', 'books'), ['image' => $image]);
    $response = $check instanceof Closure ? $check(Request::create('/api/books', 'POST'), static fn (): Response => new Response()) : null;
    echo json_encode([
        'update' => $refusal,
        'create' => $response instanceof Response ? [$response->status(), $response->getContent()] : null,
        'settings' => $resizer->settings,
    ], JSON_THROW_ON_ERROR);
} finally {
    DB::rollBack();
}
