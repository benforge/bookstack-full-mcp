<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Server;
use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\Tests\Doubles\RecordingTransport;
use BookStackFullMcp\Tests\Http\Support\Json;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationServiceProvider;
use Illuminate\View\ViewServiceProvider;

/**
 * @param Closure(Application): void $check
 */
function withServerApplication(Closure $check): void
{
    $previous = Container::getInstance();
    $facadeApp = Facade::getFacadeApplication();
    $app = new Application();

    try {
        $app->instance('config', new Repository(['view' => ['paths' => []]]));
        $app->instance('translator', new Translator(new ArrayLoader(), 'en'));
        $app->register(ValidationServiceProvider::class);
        $app->register(FilesystemServiceProvider::class);
        $app->register(ViewServiceProvider::class);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $check($app);
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($facadeApp);
        Container::setInstance($previous);
    }
}

/**
 * @param array<string, mixed> $params
 * @return array<array-key, mixed>
 */
function serverAnswer(string $method, array $params = []): array
{
    $transport = new RecordingTransport();
    $server = new Server($transport, ['users']);
    $server->start();
    $server->handle(json_encode([
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => $method,
        'params' => $params,
    ], JSON_THROW_ON_ERROR));

    $answer = json_decode($transport->sent()[0], true, flags: JSON_THROW_ON_ERROR);

    return is_array($answer) ? $answer : [];
}

it('advertises only tools without list change notifications at initialization', function (): void {
    expect(Json::array(serverAnswer('initialize'), 'result.capabilities'))->toBe(['tools' => ['listChanged' => false]]);
});

it('answers discovery and acknowledges subscriptions', function (): void {
    expect(Json::array(serverAnswer('server/discover'), 'result.supportedVersions'))->not->toBeEmpty()
        ->and(Json::string(serverAnswer('subscriptions/listen'), 'method'))->toBe('notifications/subscriptions/acknowledged');
});

it('does not apply the tool name check to ping', function (): void {
    expect(Json::array(serverAnswer('ping', ['name' => 'bookstack_users_list']), 'result'))->toBe([]);
});

it('reports an unknown method for capabilities that it does not advertise', function (string $method): void {
    expect(Json::int(serverAnswer($method), 'error.code'))->toBe(-32601);
})->with(['prompts/list', 'resources/list']);

it('checks the original JSON arguments of an enabled tool', function (): void {
    withServerApplication(function (): void {
        $answer = serverAnswer('tools/call', ['name' => 'bookstack_pages_read', 'arguments' => ['id' => 'bad']]);

        expect(Json::string($answer, 'result.content.0.text'))->toBe('The "id" argument must be of type integer.');
    });
});

it('lists the tools allowed by the settings file on the HTTP transport', function (): void {
    $data = new DataFolder(sys_get_temp_dir() . '/bsfm-' . bin2hex(random_bytes(12)));
    $data->createFolder();

    try {
        $data->createOnce(DataFolder::SETTINGS, '{"disabled_tool_families":["users","write"]}');
        withServerApplication(function (Application $app) use ($data): void {
            $app->instance(DataFolder::class, $data);
            $request = Request::create('/mcp', 'POST', content: '{"jsonrpc":"2.0","id":7,"method":"tools/list"}');
            $app->instance('request', $request);
            $answer = json_decode((string) Server::serve($request)->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $tools = Json::array((array) $answer, 'result.tools');

            expect($tools)->toHaveCount(54);
            $names = array_column($tools, 'name');
            expect($names)->not->toContain('bookstack_users_list');
            expect($names)->not->toContain('bookstack_pages_delete');
        });
    } finally {
        unlink($data->file(DataFolder::SETTINGS));
        rmdir($data->path);
    }
});
