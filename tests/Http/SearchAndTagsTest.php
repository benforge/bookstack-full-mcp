<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Tests\ExpectedCatalog;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/** @return list<string> The method and path pairs of the pinned BookStack REST routes. */
function pinnedNativeRoutes(): array
{
    // The host workflow installs the pinned BookStack source before this check.
    $source = file_get_contents(Fixtures::get()->instancePath() . '/routes/api.php');
    expect($source)->toBeString();
    preg_match_all("/^Route::(get|post|put|delete)\('([^']+)'/m", (string) $source, $matches, PREG_SET_ORDER);

    return array_map(static fn (array $match): string => strtoupper($match[1]) . ' ' . $match[2], $matches);
}

it('matches each catalog operation to a pinned BookStack REST route, except the two account lookups', function (): void {
    $native = pinnedNativeRoutes();
    $withoutRoute = [];
    foreach (Catalog::entries() as $entry) {
        $operation = $entry->operation;
        if (! in_array($operation->method . ' ' . $operation->path, $native, true)) {
            $withoutRoute[] = $operation->toolName;
            expect($operation->accountLookup)->not->toBeNull($operation->toolName);
        }
    }

    expect($withoutRoute)->toBe(ExpectedCatalog::TOOLS_WITHOUT_REST_ROUTE);
});

/**
 * Compare the MCP result with REST for the same account and query.
 *
 * @param array<string, mixed> $query
 * @param array<string, int> $routeArguments
 *
 * @return array<array-key, mixed>
 */
function searchAndTagsRead(
    string $account,
    string $token,
    string $tool,
    string $path,
    array $query,
    array $routeArguments = [],
): array {
    $native = Fixtures::get()->nativeReadAs($account, $path . '?' . http_build_query($query));
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_' . $tool, $routeArguments + $query));

    expect($native->status)->toBe(200)
        ->and(Json::get($result, 'isError'))->toBeFalse()
        ->and(Json::get($result, 'structuredContent'))->toBe($native->json());

    return $native->json();
}

it('keeps paged search results inside the requested book or chapter', function (string $scope): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('reader', OAuth::READ)->accessToken;
    $id = $scope === 'book' ? $fixtures->secondBookId() : $fixtures->chapterId();
    $path = "search/$scope/$id";
    $tool = 'search_' . $scope;
    $pages = [$fixtures->pageId('first'), $fixtures->pageId('second')];
    if ($scope === 'book') {
        $pages[] = $fixtures->pageId('same_book');
    }

    $found = [];
    for ($page = 1; $page <= count($pages) + 1; $page++) {
        $result = searchAndTagsRead('reader', $token, $tool, $path, [
            'query' => ' Scopefixture {type:page} ',
            'page' => $page,
            'count' => 1,
        ], ['id' => $id]);
        expect(Json::get($result, 'total'))->toBe(count($pages))
            ->and(Json::array($result, 'data'))->toHaveCount($page <= count($pages) ? 1 : 0);
        if ($page <= count($pages)) {
            $found[] = Json::int($result, 'data.0.id');
        }
    }
    expect($found)->toEqualCanonicalizing($pages);

    expectInvalidSearchPages($fixtures, $token, $path, $tool, $id);
})->with(['book', 'chapter']);

it('lists distinct visible tag names and counts with the native name filter and offset', function (): void {
    foreach (['reader' => 2, 'writer' => 3] as $account => $total) {
        $token = OAuth::token($account, OAuth::READ)->accessToken;
        $query = ['filter' => ['name:like' => 'MCP %'], 'sort' => '-name', 'count' => 1];

        $first = searchAndTagsRead($account, $token, 'tags_names', 'tags/names', $query);
        expect(Json::get($first, 'total'))->toBe($total)
            ->and(Json::array($first, 'data'))->toHaveCount(1)
            ->and(Json::get($first, 'data.0.name'))->toBe('MCP topic')
            ->and(Json::int($first, 'data.0.usages'))->toBe($total + 2);

        $offset = searchAndTagsRead($account, $token, 'tags_names', 'tags/names', $query + ['offset' => 1]);
        expect(Json::get($offset, 'data.0.name'))->toBe($account === 'writer' ? 'MCP hidden' : 'MCP category');

        $empty = searchAndTagsRead($account, $token, 'tags_names', 'tags/names', $query + ['offset' => $total]);
        expect(Json::array($empty, 'data'))->toBe([]);
    }
});

it('lists distinct values for one visible tag name and applies the native value filter', function (): void {
    foreach (['reader' => ['shared', 'public'], 'writer' => ['shared', 'restricted', 'public']] as $account => $values) {
        $token = OAuth::token($account, OAuth::READ)->accessToken;
        $tool = 'tags_values_for_name';
        $path = 'tags/values-for-name';
        $query = ['name' => ' MCP topic ', 'sort' => '-value'];

        $list = searchAndTagsRead($account, $token, $tool, $path, $query);
        expect(Json::get($list, 'total'))->toBe(count($values))
            ->and(array_column(Json::array($list, 'data'), 'value'))->toBe($values)
            ->and(Json::int($list, 'data.0.usages'))->toBe(3);

        $filtered = searchAndTagsRead($account, $token, $tool, $path, $query + ['filter' => ['value:like' => 'pub%']]);
        expect(array_column(Json::array($filtered, 'data'), 'value'))->toBe(['public']);

        $empty = searchAndTagsRead($account, $token, $tool, $path, ['name' => 'MCP missing']);
        expect($empty)->toEqual(['data' => [], 'total' => 0]);
    }
});

function expectInvalidSearchPages(Fixtures $fixtures, string $token, string $path, string $tool, int $id): void
{
    foreach ([['count' => 101], ['page' => 0]] as $invalid) {
        $query = ['query' => 'Scopefixture'] + $invalid;
        $native = $fixtures->nativeReadAs('reader', $path . '?' . http_build_query($query));
        $result = Mcp::result(Mcp::callTool($token, 'bookstack_' . $tool, ['id' => $id] + $query));
        expect($native->status)->toBe(422)
            ->and(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::string($result, 'content.0.text'))->toContain('BookStack returned HTTP 422');
    }
}
