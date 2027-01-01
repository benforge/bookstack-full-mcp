<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * @param array<string, mixed> $arguments
 *
 * @return array<array-key, mixed>
 */
function commentResult(string $token, string $action, array $arguments): array
{
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_comments_' . $action, $arguments));
    expect(Json::get($result, 'isError'))->toBeFalse(Json::encode($result));

    return Json::array($result, 'structuredContent');
}

function seedComment(int $page): int
{
    $rest = Fixtures::get()->nativeAs('writer', 'POST', 'comments', ['page_id' => $page, 'html' => '<p>Original comment</p>']);
    expect($rest->status)->toBe(200);

    return Json::int($rest->json(), 'id');
}

/**
 * Compare independent writes on the same page. Each gets its own IDs and timestamps.
 *
 * @param array<array-key, mixed> $mcp
 * @param array<array-key, mixed> $rest
 */
function expectCommentTwins(array $mcp, array $rest): void
{
    $unique = array_flip(['id', 'local_id', 'created_at', 'updated_at']);
    expect(array_keys($mcp))->toBe(array_keys($rest))
        ->and(array_diff_key($mcp, $unique))->toBe(array_diff_key($rest, $unique));
}

it('creates comments and replies by local number and reads the thread as REST does', function (): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('shared');
    seedComment($fixtures->pageId('writer_only'));
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $input = ['page_id' => $page, 'reply_to' => null, 'html' => '<p>Question</p>', 'content_ref' => 'bkmrk-test:1:0-4'];
    $parent = commentResult($token, 'create', $input);
    expectCommentTwins($parent, $fixtures->nativeAs('writer', 'POST', 'comments', $input)->json());
    $id = Json::int($parent, 'id');
    $local = Json::int($parent, 'local_id');
    expect($local)->not->toBe($id)
        ->and(Json::get($parent, 'content_ref'))->toBe($input['content_ref']);

    $answer = ['page_id' => $page, 'reply_to' => $local, 'html' => '<p>Answer</p>'];
    $reply = commentResult($token, 'create', $answer);
    expectCommentTwins($reply, $fixtures->nativeAs('writer', 'POST', 'comments', $answer)->json());
    expect(Json::get($reply, 'parent_id'))->toBe($local);

    $thread = commentResult(OAuth::token('reader', OAuth::READ)->accessToken, 'read', ['id' => $id]);
    expect($thread)->toBe($fixtures->nativeReadAs('reader', 'comments/' . $id)->json())
        ->and(Json::get($thread, 'html'))->toContain('Question')
        ->and(Json::array($thread, 'replies'))->toHaveCount(2)
        ->and(Json::get($thread, 'replies.0.html'))->toContain('Answer');
    expectCommentRefusal('writer', $token, 'update', 'PUT', ['id' => Json::int($reply, 'id'), 'archived' => true], 400);
});

it('edits, archives, restores and permanently deletes a comment as REST does', function (): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('shared');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $id = seedComment($page);
    $twin = seedComment($page);
    foreach ([['html' => '<p>Edited</p>'], ['archived' => true], ['archived' => false]] as $change) {
        $updated = commentResult($token, 'update', ['id' => $id] + $change);
        $rest = $fixtures->nativeAs('writer', 'PUT', 'comments/' . $twin, $change);
        expect($rest->status)->toBe(200);
        expectCommentTwins($updated, $rest->json());
        $saved = $fixtures->nativeReadAs('writer', 'comments/' . $id)->json();
        expectCommentTwins($saved, $fixtures->nativeReadAs('writer', 'comments/' . $twin)->json());
        expect(Json::get($saved, 'html'))->toContain('Edited')
            ->and(Json::get($saved, 'archived'))->toBe($change['archived'] ?? false);
    }

    $deleted = Mcp::result(Mcp::callTool($token, 'bookstack_comments_delete', ['id' => $id]));
    $rest = $fixtures->nativeAs('writer', 'DELETE', 'comments/' . $twin);
    expect([$rest->status, $rest->body])->toBe([204, ''])
        ->and(Json::get($deleted, 'isError'))->toBeFalse()
        ->and(Json::get($deleted, 'content.0.text'))->toBe('Done.')
        ->and(Database::rows('comments', ['id' => $id]))->toBe([])
        ->and(Database::rows('comments', ['id' => $twin]))->toBe([]);
});

it('lists only comments on visible pages and refuses a hidden comment as REST does', function (): void {
    $fixtures = Fixtures::get();
    $visible = seedComment($fixtures->pageId('shared'));
    $page = $fixtures->pageId('writer_only');
    $hidden = seedComment($page);
    $token = OAuth::token('second', OAuth::READ)->accessToken;
    foreach ([['sort' => '-id'], ['filter' => ['commentable_id' => $page]]] as $query) {
        $list = commentResult($token, 'list', $query);
        $rest = $fixtures->nativeReadAs('second', 'comments?' . http_build_query($query));
        expect($list)->toBe($rest->json())
            ->and(array_column(Json::array($list, 'data'), 'id'))->not->toContain($hidden);
    }

    $filtered = commentResult($token, 'list', ['filter' => ['id' => $visible]]);
    expect(Json::get($filtered, 'data.0.id'))->toBe($visible);
    expectCommentRefusal('second', $token, 'read', 'GET', ['id' => $hidden], 404);
});

/** @param array<string, int|string|bool> $arguments */
function expectCommentRefusal(string $account, string $token, string $action, string $method, array $arguments, int $status): void
{
    $path = is_int($arguments['id'] ?? null) ? 'comments/' . $arguments['id'] : 'comments';
    $rest = Fixtures::get()->nativeAs($account, $method, $path, array_diff_key($arguments, ['id' => true]));
    $response = Mcp::callTool($token, 'bookstack_comments_' . $action, $arguments);
    $result = Mcp::result($response);

    expect($rest->status)->toBe($status)
        ->and(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::get($result, 'content.0.text'))->toBe(sprintf('BookStack returned HTTP %d: %s', $status, Json::string($rest->json(), 'error.message')))
        ->and($response->body)->not->toContain('Original comment');
}

it('refuses comment writes without changing any comment', function (string $account, string $scope, string $target, int $status): void {
    $page = Fixtures::get()->pageId($target);
    $id = seedComment($page);
    $token = OAuth::token($account, $scope)->accessToken;
    $before = Database::rows('comments');
    foreach ([
        ['create', 'POST', ['page_id' => $page, 'html' => '<p>Denied</p>']],
        ['update', 'PUT', ['id' => $id, 'html' => '<p>Denied</p>']],
        ['update', 'PUT', ['id' => $id, 'archived' => true]],
        ['delete', 'DELETE', ['id' => $id]],
    ] as [$action, $method, $arguments]) {
        if ($scope === OAuth::READ) {
            $response = Mcp::callTool($token, 'bookstack_comments_' . $action, $arguments);
            expect($response->status)->toBe(403)
                ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="mcp:read mcp:write"');
        } else {
            expectCommentRefusal($account, $token, $action, $method, $arguments, $status);
        }
        expect(Database::rows('comments'))->toBe($before);
    }
})->with([
    'read consent' => ['writer', OAuth::READ, 'shared', 403],
    'no comment permissions' => ['reader', OAuth::WRITE, 'shared', 403],
    'hidden page with comment permissions' => ['second', OAuth::WRITE, 'writer_only', 404],
]);

it('requires separate rights to manage a comment even for its author', function (): void {
    $fixtures = Fixtures::get();
    $input = ['page_id' => $fixtures->pageId('shared'), 'html' => '<p>Original comment</p>'];
    $created = $fixtures->nativeAs('owner', 'POST', 'comments', $input);
    expect($created->status)->toBe(200);
    $id = Json::int($created->json(), 'id');
    $token = OAuth::token('owner', OAuth::WRITE)->accessToken;
    $before = Database::rows('comments', ['id' => $id]);

    expectCommentRefusal('owner', $token, 'update', 'PUT', ['id' => $id, 'html' => '<p>Denied</p>'], 403);
    expectCommentRefusal('owner', $token, 'update', 'PUT', ['id' => $id, 'archived' => true], 403);
    expectCommentRefusal('owner', $token, 'delete', 'DELETE', ['id' => $id], 403);
    expect(Database::rows('comments', ['id' => $id]))->toBe($before);
});

it('explains comment access and permanent deletion before consent', function (): void {
    $read = OAuth::code('writer', OAuth::READ)['consent'];
    $write = OAuth::code('writer', OAuth::WRITE)['consent'];

    expect($read)->toContain('comments');
    expect($read)->not->toContain('permanently deletes comments');
    expect($write)->toContain('permanently deletes comments');
});
