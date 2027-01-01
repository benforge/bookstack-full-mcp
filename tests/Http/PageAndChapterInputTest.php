<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

// Use an empty book for each write so that both items start at the same position.
function emptyParentBook(): int
{
    $book = Fixtures::get()->nativeApi('POST', 'books', ['name' => 'Priority ' . bin2hex(random_bytes(6))]);
    expect($book->status)->toBe(200);

    return Json::int($book->json(), 'id');
}

/**
 * @param array<string, mixed> $input
 *
 * @return array{int, int}
 */
function createPriorityTwins(string $resource, array $input): array
{
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $mcp = Mcp::result(Mcp::callTool($token, 'bookstack_' . $resource . '_create', ['book_id' => emptyParentBook()] + $input));
    $rest = Fixtures::get()->nativeAs('writer', 'POST', $resource, ['book_id' => emptyParentBook()] + $input);
    expect($rest->status)->toBe(200)
        ->and(Json::get($mcp, 'isError'))->toBeFalse(Json::string($mcp, 'content.0.text'));

    return [Json::int($mcp, 'structuredContent.id'), Json::int($rest->json(), 'id')];
}

/** @param array<string, mixed> $input */
function updatePriorityTwins(string $resource, int $mcpId, int $restId, array $input): void
{
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $mcp = Mcp::result(Mcp::callTool($token, 'bookstack_' . $resource . '_update', ['id' => $mcpId] + $input));
    $rest = Fixtures::get()->nativeAs('writer', 'PUT', $resource . '/' . $restId, $input);
    expect($rest->status)->toBe(200)
        ->and(Json::get($mcp, 'isError'))->toBeFalse(Json::string($mcp, 'content.0.text'));
}

/** @return array<string, mixed> */
function pageRevisionState(int $id): array
{
    $fixtures = Fixtures::get();
    $page = $fixtures->nativeReadAs('writer', 'pages/' . $id);
    $history = $fixtures->nativeReadAs('historian', 'revisions?' . http_build_query(['filter' => ['page_id' => $id], 'sort' => 'id']));
    expect($page->status)->toBe(200)->and($history->status)->toBe(200);

    return [
        'priority' => Json::int($page->json(), 'priority'),
        'revision_count' => Json::int($page->json(), 'revision_count'),
        'markdown' => Json::string($page->json(), 'markdown'),
        'summaries' => array_column(Json::array($history->json(), 'data'), 'changelog', 'revision_number'),
    ];
}

it('records page summaries and priorities as REST does', function (): void {
    $input = ['name' => 'Procedure', 'markdown' => 'First', 'changelog' => 'Initial steps', 'priority' => 17];
    [$mcp, $rest] = createPriorityTwins('pages', $input);
    $summaries = [1 => $input['changelog']];
    $state = pageRevisionState($mcp);
    expect($state)->toBe(pageRevisionState($rest))
        ->and($state['summaries'])->toBe($summaries);

    foreach ([['changelog' => 'Reviewed'], ['markdown' => 'Second', 'priority' => 42, 'changelog' => str_repeat('é', 180)]] as $change) {
        updatePriorityTwins('pages', $mcp, $rest, $change);
        $summaries[] = $change['changelog'];
        $state = pageRevisionState($mcp);
        expect($state)->toBe(pageRevisionState($rest))
            ->and($state['summaries'])->toBe($summaries);
    }
});

it('refuses invalid page summaries without a write', function (string $summary): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $book = emptyParentBook();
    $input = ['book_id' => $book, 'name' => 'Original', 'markdown' => 'Original'];
    $id = Json::int($fixtures->nativeAs('writer', 'POST', 'pages', $input)->json(), 'id');
    $before = Database::rows('entities', ['book_id' => $book]);
    $state = pageRevisionState($id);

    foreach (['create' => $input, 'update' => ['id' => $id, 'markdown' => 'Changed']] as $action => $fields) {
        $result = Mcp::result(Mcp::callTool($token, 'bookstack_pages_' . $action, $fields + ['changelog' => $summary]));
        expect(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::string($result, 'content.0.text'))->toStartWith(
                trim($summary) === '' ? 'Give a change summary.' : 'BookStack returned HTTP 422',
            )
            ->and(Database::rows('entities', ['book_id' => $book]))->toBe($before)
            ->and(pageRevisionState($id))->toBe($state);
    }
})->with(['', " \t ", str_repeat('x', 181)]);

/** @return array{int, mixed} */
function chapterPriorityAndTemplate(int $id): array
{
    $response = Fixtures::get()->nativeReadAs('writer', 'chapters/' . $id);
    expect($response->status)->toBe(200);
    $chapter = $response->json();
    expect($chapter)->toHaveKey('default_template_id');

    return [Json::int($chapter, 'priority'), $chapter['default_template_id']];
}

it('sets, keeps and clears the chapter template and sets priority as REST does', function (): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->nativeApi('POST', 'pages', ['book_id' => $fixtures->bookId(), 'name' => 'Chapter template', 'html' => '<p>Template</p>']);
    $template = Json::int($page->json(), 'id');
    // REST cannot mark a page as a template.
    $statement = Database::pdo()->prepare('UPDATE `' . $fixtures->database()['prefix'] . 'entity_page_data` SET template = 1 WHERE page_id = ?');
    $statement->execute([$template]);
    expect($statement->rowCount())->toBe(1);

    [$mcp, $rest] = createPriorityTwins('chapters', ['name' => 'Recovery', 'priority' => 17, 'default_template_id' => $template]);
    $state = chapterPriorityAndTemplate($mcp);
    expect($state)->toBe(chapterPriorityAndTemplate($rest))->and($state[1])->toBe($template);

    foreach ([
        [['priority' => 42], $template],
        [['default_template_id' => null], null],
        [['default_template_id' => $template], $template],
    ] as [$change, $expected]) {
        updatePriorityTwins('chapters', $mcp, $rest, $change);
        $state = chapterPriorityAndTemplate($mcp);
        expect($state)->toBe(chapterPriorityAndTemplate($rest))->and($state[1])->toBe($expected);
    }
});
