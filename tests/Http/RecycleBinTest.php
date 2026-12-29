<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/** @return array{int, int, int} Chapter, page and deletion IDs. */
function deletedChapter(): array
{
    $fixtures = Fixtures::get();
    $name = 'Recycle ' . bin2hex(random_bytes(6));
    $chapter = Json::int($fixtures->nativeApi('POST', 'chapters', [
        'book_id' => $fixtures->bookId(), 'name' => $name,
    ])->json(), 'id');
    $page = Json::int($fixtures->nativeApi('POST', 'pages', [
        'chapter_id' => $chapter, 'name' => $name, 'html' => '<p>Keep this page.</p>',
    ])->json(), 'id');
    expect($fixtures->nativeApi('DELETE', 'chapters/' . $chapter)->status)->toBe(204);

    $bin = recycleBinForChapter($chapter);
    expect(Json::int($bin, 'total'))->toBe(1);

    return [$chapter, $page, Json::int($bin, 'data.0.id')];
}

/** @return array<array-key, mixed> */
function recycleBinForChapter(int $chapter): array
{
    $query = ['filter' => ['deletable_type' => 'chapter', 'deletable_id' => $chapter]];
    $response = Fixtures::get()->nativeReadAs('recycler', 'recycle-bin?' . http_build_query($query));
    expect($response->status)->toBe(200);

    return $response->json();
}

it('lists the same recycle bin entries as REST with read consent', function (): void {
    [, , $id] = deletedChapter();
    $token = OAuth::issue('recycler', OAuth::READ)->accessToken;
    $query = ['count' => 1, 'offset' => 0, 'sort' => '-id', 'filter' => ['id' => $id]];
    $rest = Fixtures::get()->nativeReadAs('recycler', 'recycle-bin?' . http_build_query($query));
    expect($rest->status)->toBe(200)
        ->and(Json::int($rest->json(), 'data.0.id'))->toBe($id);
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_recycle_bin_list', $query));
    expect(Json::get($result, 'isError'))->toBeFalse()
        ->and(Json::get($result, 'structuredContent'))->toBe($rest->json());
});

it('changes one recycle bin entry and its contents as REST does', function (string $action, string $method, string $count): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('recycler', OAuth::WRITE)->accessToken;
    $target = deletedChapter();
    $twin = deletedChapter();
    $rest = $fixtures->nativeAs('recycler', $method, 'recycle-bin/' . $twin[2]);
    expect($rest->status)->toBe(200)
        ->and($rest->json())->toBe([$count => 2]);
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_recycle_bin_' . $action, ['deletionId' => $target[2]]));
    expect(Json::get($result, 'isError'))->toBeFalse()
        ->and(Json::get($result, 'structuredContent'))->toBe($rest->json());

    foreach ([$target, $twin] as [$chapter, $page]) {
        expect(Json::int(recycleBinForChapter($chapter), 'total'))->toBe(0);
        foreach (['chapters' => $chapter, 'pages' => $page] as $type => $id) {
            $read = $fixtures->nativeReadAs('recycler', $type . '/' . $id);
            if ($action === 'restore') {
                expect($read->status)->toBe(200)->and(Json::int($read->json(), 'id'))->toBe($id);
            } else {
                expect($read->status)->toBe(404)->and(Database::rows('entities', ['id' => $id]))->toBe([]);
            }
        }
    }
})->with([['restore', 'PUT', 'restore_count'], ['purge', 'DELETE', 'delete_count']]);

it('matches REST when one of the two recycle bin permissions is missing', function (string $user, string $action, string $method): void {
    [$chapter, , $id] = deletedChapter();
    $before = recycleBinForChapter($chapter);
    $token = OAuth::issue($user, OAuth::WRITE)->accessToken;
    $path = $method === 'GET' ? 'recycle-bin' : 'recycle-bin/' . $id;
    $rest = Fixtures::get()->nativeAs($user, $method, $path);
    expect($rest->status)->toBe(403);
    $arguments = $method === 'GET' ? [] : ['deletionId' => $id];
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_recycle_bin_' . $action, $arguments));
    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::string($result, 'content.0.text'))->toBe('BookStack returned HTTP 403: ' . Json::string($rest->json(), 'error.message'))
        ->and(recycleBinForChapter($chapter))->toBe($before);
})->with(['settings', 'restrictions'])->with([['list', 'GET'], ['restore', 'PUT'], ['purge', 'DELETE']]);

it('requires write consent before it sends a recycle bin change to BookStack', function (string $action): void {
    [$chapter, , $id] = deletedChapter();
    $before = recycleBinForChapter($chapter);
    $token = OAuth::issue('recycler', OAuth::READ)->accessToken;
    $response = Mcp::callTool($token, 'bookstack_recycle_bin_' . $action, ['deletionId' => $id]);
    expect($response->status)->toBe(403)
        ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"', 'scope="mcp:read mcp:write"')
        ->and(recycleBinForChapter($chapter))->toBe($before);
})->with(['restore', 'purge']);
