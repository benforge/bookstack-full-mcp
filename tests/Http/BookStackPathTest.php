<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;
use BookStackFullMcp\Tests\Http\Support\TokenSet;

/**
 * @return array<array-key, mixed>
 */
function httpToolResult(HttpResponse $response): array
{
    expect($response->status)->toBe(200);

    return Json::array($response->json(), 'result');
}

function httpPageCount(string $name): int
{
    $response = Fixtures::get()->nativeApi('GET', 'pages?' . http_build_query(['filter' => ['name' => $name]]));

    return Json::int($response->json(), 'total');
}

/**
 * Gives the role of the "revocable" account its seeded rights minus the
 * removed ones. A test calls it first, so it does not depend on an earlier run.
 *
 * @param list<string> $removed
 */
function httpRevocableRights(array $removed = []): HttpResponse
{
    $fixtures = Fixtures::get();

    return $fixtures->nativeApi('PUT', 'roles/' . $fixtures->roleId('revocable'), [
        'permissions' => array_values(array_diff($fixtures->contentPermissions(), $removed)),
    ]);
}

/**
 * @return array<string, mixed>
 */
function httpNewPage(string $name): array
{
    return ['book_id' => Fixtures::get()->bookId(), 'name' => $name, 'html' => '<p>Created by the HTTP checks.</p>'];
}

/**
 * Runs the authorization flow for the scope and returns the consent page with the tokens.
 *
 * @return array{consent: ?string, tokens: TokenSet}
 */
function httpConsent(string $user, string $scope): array
{
    $code = OAuth::code($user, $scope);
    $exchange = OAuth::exchange($code['code'], $code['verifier']);

    expect($exchange->status)->toBe(200);

    return ['consent' => $code['consent'], 'tokens' => TokenSet::from($exchange->json())];
}

/**
 * The stored grant of an access token: account and client.
 *
 * @return array<string, mixed>
 */
function httpStoredGrant(string $accessToken): array
{
    return Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $accessToken)])[0] ?? [];
}

/*
 * One account and one client go through the whole path: read consent and
 * read, refused write, separate write consent, then creation and its audit.
 */
it('reads, refuses the write, asks for the write consent and creates a page, for one account and one client', function (): void {
    $fixtures = Fixtures::get();
    $shared = $fixtures->pageId('shared');
    $name = 'Created through MCP ' . bin2hex(random_bytes(4));

    $read = httpConsent('writer', OAuth::READ);
    $readResult = httpToolResult(Mcp::callTool($read['tokens']->accessToken, 'bookstack_pages_read', ['id' => $shared]));
    $nativeRead = $fixtures->nativeApi('GET', 'pages/' . $shared)->json();
    $refused = Mcp::callTool($read['tokens']->accessToken, 'bookstack_pages_create', httpNewPage($name));
    $pagesAfterRefusal = httpPageCount($name);

    expectWriteConsentPage($fixtures, $shared, $name, $read, $readResult, $nativeRead, $refused, $pagesAfterRefusal);
});

it('lets BookStack refuse a write after the account loses the create right', function (): void {
    expect(httpRevocableRights()->status)->toBe(200);
    $write = httpConsent('revocable', OAuth::WRITE);

    $allowed = httpToolResult(Mcp::callTool($write['tokens']->accessToken, 'bookstack_pages_create', httpNewPage('Before right removal ' . bin2hex(random_bytes(4)))));

    $update = httpRevocableRights(['page-create-all']);
    $name = 'After right removal ' . bin2hex(random_bytes(4));
    $refused = httpToolResult(Mcp::callTool($write['tokens']->accessToken, 'bookstack_pages_create', httpNewPage($name)));

    expect(Json::get($allowed, 'isError'))->toBeFalse()
        ->and($update->status)->toBe(200)
        ->and(Json::get($refused, 'isError'))->toBeTrue()
        ->and(Json::encode($refused))->toContain('403')
        ->and(httpPageCount($name))->toBe(0);
});

it('refuses every MCP call after the account loses API access', function (): void {
    expect(httpRevocableRights()->status)->toBe(200);
    $read = OAuth::issue('revocable', OAuth::READ);

    expect(Mcp::initialize($read->accessToken, Mcp::CURRENT)->status)->toBe(200)
        ->and(httpRevocableRights(['access-api'])->status)->toBe(200)
        ->and(Mcp::initialize($read->accessToken, Mcp::CURRENT)->status)->toBe(403);
});

it('keeps the native authentication of /api', function (): void {
    $fixtures = Fixtures::get();
    $url = $fixtures->baseUrl() . '/api/pages';

    $anonymous = Http::send('GET', $url, ['Accept' => 'application/json']);
    $oauth = Http::send('GET', $url, ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . OAuth::token('writer', OAuth::READ)->accessToken]);
    $native = $fixtures->nativeApi('GET', 'pages');

    expect($anonymous->status)->toBe(401)
        ->and($anonymous->header('WWW-Authenticate'))->toBeNull()
        ->and($oauth->status)->toBe(401)
        ->and($native->status)->toBe(200);
});

it('gives back the Laravel context after internal calls of distinct accounts that end or fail, in one application', function (): void {
    $fixtures = Fixtures::get();
    $result = json_decode(Script::run('routing-probe.php', [
        $fixtures->instancePath(),
        (string) $fixtures->userId('writer'),
        (string) $fixtures->userId('second'),
        (string) $fixtures->pageId('writer_only'),
    ]), true);

    expect($result)->toBeArray();

    if (!is_array($result)) {
        return;
    }

    $checks = Json::array($result, 'unchanged');
    $changed = routingProbeChanges($checks);

    expect(Json::get($result, 'statuses'))->toBe(['writer' => 200, 'second' => 404, 'writer again' => 200])
        ->and(Json::get($result, 'unknown'))->toBe('Unknown tool "bookstack_unknown_probe".')
        ->and(Json::get($result, 'unknown dispatched'))->toBeFalse()
        ->and(Json::get($result, 'zip'))->toBe(200)
        ->and(Json::get($result, 'error'))->toBe('Probe failure after the internal route matched.')
        ->and(array_keys($checks))->toBe(['after writer', 'after second', 'after writer again', 'after ZIP', 'after error'])
        ->and($changed)->toBe([])
        ->and(Json::array($checks, 'after error'))->toHaveKeys([
            'container request', 'request facade', 'container route', 'router route', 'router request',
            'default guard', 'resolved guards', 'guard users', 'request rebinding callbacks',
        ]);
});

it('isolates two successive requests of distinct accounts', function (): void {
    $fixtures = Fixtures::get();
    $writer = OAuth::token('writer', OAuth::READ)->accessToken;
    $second = OAuth::token('second', OAuth::READ)->accessToken;
    $page = ['id' => $fixtures->pageId('writer_only')];

    $first = httpToolResult(Mcp::callTool($writer, 'bookstack_pages_read', $page));
    $other = httpToolResult(Mcp::callTool($second, 'bookstack_pages_read', $page));
    $again = httpToolResult(Mcp::callTool($writer, 'bookstack_pages_read', $page));

    $secondWrite = httpConsent('second', OAuth::WRITE);
    $created = httpToolResult(Mcp::callTool($secondWrite['tokens']->accessToken, 'bookstack_pages_create', httpNewPage('Second account page ' . bin2hex(random_bytes(4)))));
    $native = $fixtures->nativeApi('GET', 'pages/' . Json::int($created, 'structuredContent.id'))->json();

    expect(Json::get($first, 'isError'))->toBeFalse()
        ->and(Json::get($other, 'isError'))->toBeTrue()
        ->and(Json::encode($other))->toContain('404')
        ->and(Json::get($again, 'isError'))->toBeFalse()
        ->and(Json::get($native, 'created_by.id'))->toBe($fixtures->userId('second'));
});

it('gives the text export and the file export link of a page only to an account that can see it', function (): void {
    $fixtures = Fixtures::get();
    $writer = OAuth::token('writer', OAuth::READ)->accessToken;
    $second = OAuth::token('second', OAuth::READ)->accessToken;
    $page = ['id' => $fixtures->pageId('writer_only')];

    $text = httpToolResult(Mcp::callTool($writer, 'bookstack_pages_export_plaintext', $page));
    $link = httpToolResult(Mcp::callTool($writer, 'bookstack_pages_export_pdf', $page));
    $refused = httpToolResult(Mcp::callTool($second, 'bookstack_pages_export_plaintext', $page));
    $native = $fixtures->nativeReadAs('writer', 'pages/' . $page['id'] . '/export/plaintext');

    expect(Json::get($text, 'isError'))->toBeFalse()
        ->and(Json::string($text, 'content.0.text'))->toBe($native->body)
        ->and(Json::get($link, 'isError'))->toBeFalse()
        ->and(Json::string($link, 'content.0.text'))->toContain($fixtures->baseUrl() . '/books/', '/export/pdf')
        ->and(Json::get($refused, 'isError'))->toBeTrue()
        ->and(Json::encode($refused))->toContain('404');
});

it('refuses arguments outside the closed schema of a tool, before any BookStack call', function (string $tool, array $arguments): void {
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $name = 'Refused by the schema ' . bin2hex(random_bytes(4));
    $sent = [];

    foreach ($arguments as $key => $value) {
        if (is_string($key)) {
            $sent[$key] = $value === 'NAME' ? $name : $value;
        }
    }

    $result = httpToolResult(Mcp::callTool($token, $tool, $sent));

    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::encode($result))->not->toContain('BookStack returned')
        ->and(httpPageCount($name))->toBe(0);
})->with([
    'an unknown argument' => ['bookstack_pages_create', ['book_id' => 1, 'name' => 'NAME', 'html' => '<p>x</p>', 'owned_by' => 1]],
    'a missing required argument' => ['bookstack_pages_read', []],
    'a string for an integer' => ['bookstack_pages_read', ['id' => '1/../2']],
    'an integer for a string' => ['bookstack_pages_create', ['book_id' => 1, 'name' => 42, 'html' => '<p>x</p>']],
]);

/**
 * @param array{consent: string|null, tokens: TokenSet} $read
 * @param array<array-key, mixed> $readResult
 * @param array<array-key, mixed> $nativeRead
 */
function expectWriteConsentPage(Fixtures $fixtures, int $shared, string $name, array $read, array $readResult, array $nativeRead, HttpResponse $refused, int $pagesAfterRefusal): void
{
    $write = httpConsent('writer', OAuth::WRITE);
    $created = httpToolResult(Mcp::callTool($write['tokens']->accessToken, 'bookstack_pages_create', httpNewPage($name), Mcp::MODERN));
    $pageId = Json::int($created, 'structuredContent.id');
    $nativePage = $fixtures->nativeApi('GET', 'pages/' . $pageId)->json();
    $audit = $fixtures->nativeApi('GET', 'audit-log?' . http_build_query([
        'filter' => ['type' => 'page_create', 'loggable_id' => $pageId],
    ]))->json();
    $readGrant = httpStoredGrant($read['tokens']->accessToken);
    $writeGrant = httpStoredGrant($write['tokens']->accessToken);

    expect($read['consent'])->toContain('mcp:read')
        ->and($read['consent'])->not->toContain('mcp:write')
        ->and($read['tokens']->scope)->toBe(OAuth::READ)
        ->and(Json::get($readResult, 'isError'))->toBeFalse()
        ->and(Json::get($readResult, 'structuredContent.id'))->toBe($shared)
        ->and(Json::get($readResult, 'structuredContent.name'))->toBe(Json::get($nativeRead, 'name'))
        ->and(Json::get($readResult, 'structuredContent.html'))->toBe(Json::get($nativeRead, 'html'))
        ->and($refused->status)->toBe(403)
        ->and($refused->header('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="mcp:read mcp:write"')
        ->and($pagesAfterRefusal)->toBe(0);
    expectPageCreatedWithWriteConsent($fixtures, $write, $readGrant, $writeGrant, $created, $nativePage, $name, $audit);
}

/**
 * @param array{consent: string|null, tokens: TokenSet} $write
 * @param array<array-key, mixed> $readGrant
 * @param array<array-key, mixed> $writeGrant
 * @param array<array-key, mixed> $created
 * @param array<array-key, mixed> $nativePage
 * @param array<array-key, mixed> $audit
 */
function expectPageCreatedWithWriteConsent(Fixtures $fixtures, array $write, array $readGrant, array $writeGrant, array $created, array $nativePage, string $name, array $audit): void
{
    expect($write['consent'])->toContain('mcp:write')
        ->and($write['tokens']->scope)->toBe(OAuth::WRITE)
        ->and($readGrant['user_id'] ?? null)->toBe($fixtures->userId('writer'))
        ->and($writeGrant['user_id'] ?? null)->toBe($fixtures->userId('writer'))
        ->and($writeGrant['client_id'] ?? null)->toBe($readGrant['client_id'] ?? null)->toBe($fixtures->cimdClient()->id)
        ->and(Json::get($created, 'isError'))->toBeFalse()
        ->and(Json::get($nativePage, 'name'))->toBe($name)
        ->and(Json::get($nativePage, 'book_id'))->toBe($fixtures->bookId())
        ->and(Json::get($nativePage, 'created_by.id'))->toBe($fixtures->userId('writer'))
        ->and(Json::get($audit, 'total'))->toBe(1)
        ->and(Json::get($audit, 'data.0.user_id'))->toBe($fixtures->userId('writer'));
}

/**
 * @param array<array-key, mixed> $checks
 * @return list<string>
 */
function routingProbeChanges(array $checks): array
{
    $changed = [];

    foreach ($checks as $moment => $items) {
        foreach (is_array($items) ? $items : [] as $item => $same) {
            if ($same !== true) {
                $changed[] = $moment . ': ' . $item;
            }
        }
    }

    return $changed;
}
