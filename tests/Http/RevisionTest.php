<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * Creates a Markdown page with three revisions as the historian account,
 * which can view revisions and edit and delete pages.
 *
 * @return array{page: int, revisions: list<int>}
 */
function revisionPage(string $name): array
{
    $fixtures = Fixtures::get();
    $created = $fixtures->nativeAs('historian', 'POST', 'pages', ['book_id' => $fixtures->bookId(), 'name' => $name, 'markdown' => 'First text']);
    expect($created->status)->toBe(200);
    $page = Json::int($created->json(), 'id');

    foreach (['Second text', 'Third text'] as $markdown) {
        expect($fixtures->nativeAs('historian', 'PUT', 'pages/' . $page, ['markdown' => $markdown])->status)->toBe(200);
    }

    return ['page' => $page, 'revisions' => revisionIds('historian', $page)];
}

/**
 * The revision IDs of a page that the native API lists for an account, in creation order.
 *
 * @return list<int>
 */
function revisionIds(string $account, int $page): array
{
    $list = Fixtures::get()->nativeReadAs($account, 'revisions?' . http_build_query(['filter' => ['page_id' => $page], 'sort' => 'id']));
    expect($list->status)->toBe(200);

    return array_values(array_filter(array_column(Json::array($list->json(), 'data'), 'id'), is_int(...)));
}

/**
 * @param array<string, mixed> $arguments
 *
 * @return array<array-key, mixed>
 */
function revisionResult(string $token, string $action, array $arguments): array
{
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_revisions_' . $action, $arguments));
    expect(Json::get($result, 'isError'))->toBeFalse(Json::encode($result));

    return Json::array($result, 'structuredContent');
}

/** The native path of a revision tool. */
function revisionPath(string $action, ?int $id): string
{
    return match ($action) {
        'list' => 'revisions',
        'changes' => 'revisions/' . $id . '/changes',
        default => 'revisions/' . $id,
    };
}

/** The HTTP method of a revision tool. */
function revisionMethod(string $action): string
{
    return ['restore' => 'PUT', 'delete' => 'DELETE'][$action] ?? 'GET';
}

/**
 * Restores or deletes a revision by MCP and its twin by REST. Both give no content.
 */
function revisionDone(string $token, string $action, int $id, int $twin): void
{
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_revisions_' . $action, ['id' => $id]));
    $rest = Fixtures::get()->nativeAs('historian', revisionMethod($action), revisionPath($action, $twin));

    expect([$rest->status, $rest->body])->toBe([204, ''])
        ->and(Json::get($result, 'isError'))->toBeFalse(Json::encode($result))
        ->and(Json::get($result, 'content.0.text'))->toBe('Done.');
}

/**
 * The fields of a page that a restore changes. Twin pages have other IDs, names, slugs and dates.
 *
 * @return array<string, mixed>
 */
function revisionPageState(int $page): array
{
    $read = Fixtures::get()->nativeReadAs('historian', 'pages/' . $page)->json();
    $list = Fixtures::get()->nativeReadAs('historian', 'revisions?' . http_build_query(['filter' => ['page_id' => $page], 'sort' => 'id']))->json();

    return [
        'html' => Json::get($read, 'html'),
        'markdown' => Json::get($read, 'markdown'),
        'revision_count' => Json::get($read, 'revision_count'),
        'history' => array_column(Json::array($list, 'data'), 'changelog'),
    ];
}

/**
 * Calls a revision tool that BookStack refuses, and the same route by REST.
 * The error is the error of REST, and the result gives no content.
 */
function expectRevisionRefusal(string $account, string $token, string $action, ?int $id, int $status): void
{
    $arguments = $id === null ? [] : ['id' => $id];
    $rest = Fixtures::get()->nativeAs($account, revisionMethod($action), revisionPath($action, $id));
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_revisions_' . $action, $arguments));
    // BookStack gives the refusal of the current revision as a message without an error object.
    $json = $rest->json();
    $message = Json::get($json, 'error') === null ? Json::string($json, 'message') : Json::string($json, 'error.message');

    expect($rest->status)->toBe($status)
        ->and(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::get($result, 'content.0.text'))->toBe(sprintf('BookStack returned HTTP %d: %s', $status, $message));
}

/**
 * The revisions of every page, and the page as the admin reads it.
 *
 * @return array{list<array<string, mixed>>, array<array-key, mixed>}
 */
function revisionState(int $page): array
{
    $read = Fixtures::get()->nativeApi('GET', 'pages/' . $page);
    expect($read->status)->toBe(200);

    return [Database::rows('page_revisions'), $read->json()];
}

/**
 * Lists the revisions of a page, reads the first one and compares the second
 * one with it, by MCP and by REST as the historian account.
 *
 * @param list<int> $revisions
 */
function expectRevisionReads(string $token, int $page, array $revisions): void
{
    $fixtures = Fixtures::get();
    $query = ['filter' => ['page_id' => $page], 'sort' => 'id'];
    $list = revisionResult($token, 'list', $query);
    expect($list)->toBe($fixtures->nativeReadAs('historian', 'revisions?' . http_build_query($query))->json())
        ->and(Json::get($list, 'total'))->toBe(3);

    $read = revisionResult($token, 'read', ['id' => $revisions[0]]);
    expect($read)->toBe($fixtures->nativeReadAs('historian', 'revisions/' . $revisions[0])->json())
        ->and(Json::get($read, 'markdown'))->toBe('First text')
        ->and(Json::string($read, 'raw_html'))->toContain('First text');

    $changes = revisionResult($token, 'changes', ['id' => $revisions[1]]);
    expect($changes)->toBe($fixtures->nativeReadAs('historian', 'revisions/' . $revisions[1] . '/changes')->json())
        ->and(Json::get($changes, 'previous_revision_id'))->toBe($revisions[0])
        ->and(Json::string($changes, 'html_diff'))->toContain('Second');
}

it('lists, reads, compares, restores and deletes page revisions as REST does', function (): void {
    $mcp = revisionPage('Revision cycle by MCP');
    $rest = revisionPage('Revision cycle by REST');
    $token = OAuth::token('historian', OAuth::WRITE)->accessToken;
    [$first, $second, $third] = $mcp['revisions'];
    expectRevisionReads($token, $mcp['page'], $mcp['revisions']);

    revisionDone($token, 'restore', $first, $rest['revisions'][0]);
    $restored = revisionPageState($mcp['page']);
    expect($restored)->toBe(revisionPageState($rest['page']))
        ->and($restored['markdown'])->toBe('First text')
        ->and($restored['revision_count'])->toBe(4)
        ->and(Json::string($restored, 'history.3'))->toStartWith('Restored from #1');

    revisionDone($token, 'delete', $second, $rest['revisions'][1]);
    $remaining = revisionIds('historian', $mcp['page']);
    expect($remaining)->toHaveCount(3)
        ->and($remaining)->not->toContain($second)
        ->and(array_slice($remaining, 0, 2))->toBe([$first, $third])
        ->and(revisionPageState($mcp['page']))->toBe(revisionPageState($rest['page']))
        ->and(Database::rows('page_revisions', ['id' => $second]))->toBe([]);
});

it('refuses to delete the current revision of a page as REST does', function (): void {
    $page = revisionPage('Revision current');
    $current = $page['revisions'][2];
    $before = revisionState($page['page']);

    expectRevisionRefusal('historian', OAuth::token('historian', OAuth::WRITE)->accessToken, 'delete', $current, 400);
    expect(revisionState($page['page']))->toBe($before)
        ->and(revisionIds('historian', $page['page']))->toBe($page['revisions']);
});

it('refuses each revision tool as REST does without permission to view revisions', function (): void {
    $page = revisionPage('Revision without permission');
    [$first, $second] = $page['revisions'];
    $token = OAuth::token('second', OAuth::WRITE)->accessToken;
    $before = revisionState($page['page']);

    expectRevisionRefusal('second', $token, 'list', null, 403);
    foreach (['read' => $first, 'changes' => $second, 'restore' => $first, 'delete' => $first] as $action => $id) {
        expectRevisionRefusal('second', $token, $action, $id, 403);
    }

    expect(revisionState($page['page']))->toBe($before);
});

it('hides the revisions of a page that the account cannot see, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('writer_only');
    $hidden = Database::rows('page_revisions', ['page_id' => $page]);
    expect($hidden)->not->toBeEmpty();
    $id = Json::int($hidden[0] ?? [], 'id');
    $token = OAuth::token('historian', OAuth::WRITE)->accessToken;
    $before = revisionState($page);

    $query = ['filter' => ['page_id' => $page]];
    $list = revisionResult($token, 'list', $query);
    expect($list)->toBe($fixtures->nativeReadAs('historian', 'revisions?' . http_build_query($query))->json())
        ->and(Json::array($list, 'data'))->toBe([]);
    foreach (['read', 'changes', 'restore', 'delete'] as $action) {
        expectRevisionRefusal('historian', $token, $action, $id, 404);
    }

    expect(revisionState($page))->toBe($before);
});

it('refuses to restore or delete a revision without permission to edit or delete its page, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $page = revisionPage('Revision without page rights');
    $token = OAuth::token('reviewer', OAuth::WRITE)->accessToken;
    $before = revisionState($page['page']);

    $query = ['filter' => ['page_id' => $page['page']]];
    expect(revisionResult($token, 'list', $query))->toBe($fixtures->nativeReadAs('reviewer', 'revisions?' . http_build_query($query))->json());
    expectRevisionRefusal('reviewer', $token, 'restore', $page['revisions'][0], 403);
    expectRevisionRefusal('reviewer', $token, 'delete', $page['revisions'][0], 403);

    expect(revisionState($page['page']))->toBe($before);
});

it('refuses to restore or delete a revision with a read token before BookStack', function (): void {
    $page = revisionPage('Revision with a read token');
    $token = OAuth::token('historian', OAuth::READ)->accessToken;
    $before = revisionState($page['page']);

    foreach (['restore', 'delete'] as $action) {
        $response = Mcp::callTool($token, 'bookstack_revisions_' . $action, ['id' => $page['revisions'][0]]);
        expect($response->status)->toBe(403)
            ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="mcp:read mcp:write"');
    }

    expect(revisionState($page['page']))->toBe($before);
});

it('explains revision access, restore and permanent deletion before consent', function (): void {
    $read = OAuth::code('historian', OAuth::READ)['consent'];
    $write = OAuth::code('historian', OAuth::WRITE)['consent'];

    expect($read)->toContain('compare revisions');
    expect($read)->not->toContain('permanently deletes revisions');
    expect($write)->toContain('restore and delete revisions', 'permanently deletes revisions');
});
