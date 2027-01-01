<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\ExpectedCatalog;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * @param array<array-key, mixed> $result
 *
 * @return array<string, array{readOnlyHint: mixed, destructiveHint: mixed}>
 */
function httpToolHints(array $result): array
{
    $tools = Json::array($result, 'tools');
    $hints = [];

    foreach ($tools as $tool) {
        if (is_array($tool) && is_string($tool['name'] ?? null)) {
            $annotations = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
            $hints[$tool['name']] = [
                'readOnlyHint' => $annotations['readOnlyHint'] ?? null,
                'destructiveHint' => $annotations['destructiveHint'] ?? null,
            ];
        }
    }

    ksort($hints);

    return $hints;
}

/**
 * Negotiates the profile as a client of that profile does.
 */
function httpNegotiate(string $token, string $profile): HttpResponse
{
    return $profile === Mcp::MODERN
        ? Mcp::modern($token, 'server/discover')
        : Mcp::initialize($token, $profile);
}

/**
 * Ends the handshake of a profile with initialize. Profile 2026-07-28 has no handshake.
 */
function httpInitialized(string $token, string $profile): ?HttpResponse
{
    return $profile === Mcp::MODERN ? null : Mcp::notify($token, 'notifications/initialized', $profile);
}

function httpListTools(string $token, string $profile): HttpResponse
{
    return $profile === Mcp::MODERN
        ? Mcp::modern($token, 'tools/list')
        : Mcp::legacy($token, 'tools/list', [], $profile);
}

dataset('profiles', [
    '2026-07-28 with server/discover' => [Mcp::MODERN],
    '2025-11-25 with initialize' => [Mcp::CURRENT],
    '2025-06-18 for Codex with initialize' => [Mcp::CODEX],
]);

it('negotiates the profile, ends the handshake, discovers the read tool and calls it', function (string $profile): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $page = $fixtures->pageId('shared');

    $negotiation = Mcp::result(httpNegotiate($token, $profile));
    $initialized = httpInitialized($token, $profile);
    $tools = Mcp::result(httpListTools($token, $profile));
    $call = Mcp::result(Mcp::callTool($token, 'bookstack_pages_read', ['id' => $page], $profile));
    $native = $fixtures->nativeReadAs('writer', 'pages/' . $page);

    expect(Json::get($negotiation, $profile === Mcp::MODERN ? 'supportedVersions' : 'protocolVersion'))
        ->toBe($profile === Mcp::MODERN ? [Mcp::MODERN] : $profile)
        // Streamable HTTP accepts a notification with 202 and no body.
        ->and($initialized === null ? null : [$initialized->status, $initialized->body])
        ->toBe($profile === Mcp::MODERN ? null : [202, ''])
        ->and(httpToolHints($tools))->toBe(ExpectedCatalog::hints())
        // One page holds the whole catalog, also for a client that does not follow nextCursor.
        ->and(Json::get($tools, 'nextCursor'))->toBeNull()
        ->and(Json::get($call, 'isError'))->toBeFalse()
        ->and($native->status)->toBe(200)
        ->and(Json::get($call, 'structuredContent'))->toBe($native->json());
})->with('profiles');

/**
 * Sends a request with the method and the parameters of a profile.
 *
 * @param array<string, mixed> $params
 */
function httpRequest(string $token, string $method, array $params, string $profile): HttpResponse
{
    return $profile === Mcp::MODERN
        ? Mcp::modern($token, $method, $params)
        : Mcp::legacy($token, $method, $params, $profile);
}

it('declares only the tools capability and refuses the methods of the other capabilities', function (string $profile): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $negotiation = Mcp::result(httpNegotiate($token, $profile));
    httpInitialized($token, $profile);

    expect(array_keys(Json::array($negotiation, 'capabilities')))->toBe(['tools']);

    // The methods of the prompts, resources and completions capabilities, which the module does not declare.
    expectUndeclaredMcpMethods($token, $profile);

    // The tools methods stay available.
    expect(Json::array(Mcp::result(httpListTools($token, $profile)), 'tools'))->toHaveCount(count(ExpectedCatalog::ENTRIES));
})->with('profiles');

it('answers an unknown initialize version with a version it supports', function (): void {
    $response = Mcp::initialize(OAuth::token('writer', OAuth::READ)->accessToken, '2024-01-01');

    $result = Mcp::result($response);
    expect(Json::get($result, 'protocolVersion'))->toBe(Mcp::CURRENT);
});

it('refuses a modern request whose Mcp-Method header does not match the body', function (): void {
    $response = Mcp::modern(OAuth::token('writer', OAuth::READ)->accessToken, 'tools/list', [], ['Mcp-Method' => 'tools/call']);

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error.message'))->toContain('Header mismatch');
});

it('refuses a tool that is not in the closed registry', function (string $profile): void {
    $response = Mcp::callTool(OAuth::token('writer', OAuth::READ)->accessToken, 'bookstack_widgets_delete', ['id' => 1], $profile);

    expect(Json::get($response->json(), 'error.message'))->toContain('bookstack_widgets_delete')->toContain('not found');
})->with('profiles');

const HTTP_EXPECTED_SCHEMAS = [
    'bookstack_attachments_create' => [['uploaded_to' => 'integer', 'name' => 'string', 'file' => 'object', 'link' => 'string'], ['uploaded_to', 'name']],
    'bookstack_attachments_delete' => [['id' => 'integer'], ['id']],
    'bookstack_attachments_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_attachments_read' => [['id' => 'integer'], ['id']],
    'bookstack_attachments_update' => [['id' => 'integer', 'uploaded_to' => 'integer', 'name' => 'string', 'file' => 'object', 'link' => 'string'], ['id']],
    'bookstack_audit_log_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_books_create' => [['name' => 'string', 'description' => 'string', 'description_html' => 'string', 'tags' => 'array', 'image' => ['object', 'null'], 'default_template_id' => ['integer', 'null']], ['name']],
    'bookstack_books_delete' => [['id' => 'integer'], ['id']],
    'bookstack_books_export_html' => [['id' => 'integer'], ['id']],
    'bookstack_books_export_markdown' => [['id' => 'integer'], ['id']],
    'bookstack_books_export_pdf' => [['id' => 'integer'], ['id']],
    'bookstack_books_export_plaintext' => [['id' => 'integer'], ['id']],
    'bookstack_books_export_zip' => [['id' => 'integer'], ['id']],
    'bookstack_books_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_books_read' => [['id' => 'integer'], ['id']],
    'bookstack_books_update' => [['id' => 'integer', 'name' => 'string', 'description' => 'string', 'description_html' => 'string', 'tags' => 'array', 'image' => ['object', 'null'], 'default_template_id' => ['integer', 'null']], ['id']],
    'bookstack_chapters_create' => [['book_id' => 'integer', 'name' => 'string', 'description' => 'string', 'description_html' => 'string', 'tags' => 'array', 'default_template_id' => ['integer', 'null'], 'priority' => 'integer'], ['book_id', 'name']],
    'bookstack_chapters_delete' => [['id' => 'integer'], ['id']],
    'bookstack_chapters_export_html' => [['id' => 'integer'], ['id']],
    'bookstack_chapters_export_markdown' => [['id' => 'integer'], ['id']],
    'bookstack_chapters_export_pdf' => [['id' => 'integer'], ['id']],
    'bookstack_chapters_export_plaintext' => [['id' => 'integer'], ['id']],
    'bookstack_chapters_export_zip' => [['id' => 'integer'], ['id']],
    'bookstack_chapters_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_chapters_read' => [['id' => 'integer'], ['id']],
    'bookstack_chapters_update' => [['id' => 'integer', 'book_id' => 'integer', 'name' => 'string', 'description' => 'string', 'description_html' => 'string', 'tags' => 'array', 'default_template_id' => ['integer', 'null'], 'priority' => 'integer'], ['id']],
    'bookstack_comments_create' => [['page_id' => 'integer', 'reply_to' => ['integer', 'null'], 'html' => 'string', 'content_ref' => 'string'], ['page_id', 'html']],
    'bookstack_comments_delete' => [['id' => 'integer'], ['id']],
    'bookstack_comments_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_comments_read' => [['id' => 'integer'], ['id']],
    'bookstack_comments_update' => [['id' => 'integer', 'html' => 'string', 'archived' => 'boolean'], ['id']],
    'bookstack_images_create' => [['type' => 'string', 'uploaded_to' => 'integer', 'name' => 'string', 'image' => 'object'], ['type', 'uploaded_to', 'image']],
    'bookstack_images_delete' => [['id' => 'integer'], ['id']],
    'bookstack_images_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_images_read' => [['id' => 'integer'], ['id']],
    'bookstack_images_read_data' => [['id' => 'integer'], ['id']],
    'bookstack_images_read_data_for_url' => [['url' => 'string'], ['url']],
    'bookstack_images_update' => [['id' => 'integer', 'name' => 'string', 'image' => 'object'], ['id']],
    'bookstack_imports_create' => [['file' => 'object'], ['file']],
    'bookstack_imports_delete' => [['id' => 'integer'], ['id']],
    'bookstack_imports_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_imports_read' => [['id' => 'integer'], ['id']],
    'bookstack_imports_run' => [['id' => 'integer', 'parent_type' => 'string', 'parent_id' => 'integer'], ['id']],
    'bookstack_pages_create' => [['book_id' => 'integer', 'chapter_id' => 'integer', 'name' => 'string', 'html' => 'string', 'markdown' => 'string', 'tags' => 'array', 'changelog' => 'string', 'priority' => 'integer'], ['name']],
    'bookstack_pages_delete' => [['id' => 'integer'], ['id']],
    'bookstack_pages_outline' => [['id' => 'integer'], ['id']],
    'bookstack_pages_read_section' => [['id' => 'integer', 'section' => 'string'], ['id', 'section']],
    'bookstack_pages_append' => [['id' => 'integer', 'revision_count' => 'integer', 'changelog' => 'string', 'content' => 'string'], ['id', 'revision_count', 'changelog', 'content']],
    'bookstack_pages_replace_section' => [['id' => 'integer', 'revision_count' => 'integer', 'changelog' => 'string', 'content' => 'string', 'section' => 'string'], ['id', 'revision_count', 'changelog', 'content', 'section']],
    'bookstack_pages_replace_text' => [['id' => 'integer', 'revision_count' => 'integer', 'changelog' => 'string', 'content' => 'string', 'find' => 'string'], ['id', 'revision_count', 'changelog', 'content', 'find']],
    'bookstack_pages_export_html' => [['id' => 'integer'], ['id']],
    'bookstack_pages_export_markdown' => [['id' => 'integer'], ['id']],
    'bookstack_pages_export_pdf' => [['id' => 'integer'], ['id']],
    'bookstack_pages_export_plaintext' => [['id' => 'integer'], ['id']],
    'bookstack_pages_export_zip' => [['id' => 'integer'], ['id']],
    'bookstack_pages_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_pages_read' => [['id' => 'integer'], ['id']],
    'bookstack_pages_update' => [['id' => 'integer', 'book_id' => 'integer', 'chapter_id' => 'integer', 'name' => 'string', 'html' => 'string', 'markdown' => 'string', 'tags' => 'array', 'changelog' => 'string', 'priority' => 'integer'], ['id']],
    'bookstack_content_permissions_read' => [['contentType' => 'string', 'contentId' => 'integer'], ['contentType', 'contentId']],
    'bookstack_content_permissions_update' => [['contentType' => 'string', 'contentId' => 'integer', 'owner_id' => 'integer', 'role_permissions' => 'array', 'fallback_permissions' => ['object', 'null']], ['contentType', 'contentId']],
    'bookstack_content_permissions_choices_list' => [['search' => 'string'], []],
    'bookstack_recycle_bin_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_recycle_bin_purge' => [['deletionId' => 'integer'], ['deletionId']],
    'bookstack_recycle_bin_restore' => [['deletionId' => 'integer'], ['deletionId']],
    'bookstack_revisions_changes' => [['id' => 'integer'], ['id']],
    'bookstack_revisions_delete' => [['id' => 'integer'], ['id']],
    'bookstack_revisions_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_revisions_read' => [['id' => 'integer'], ['id']],
    'bookstack_revisions_restore' => [['id' => 'integer'], ['id']],
    'bookstack_roles_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_roles_read' => [['id' => 'integer'], ['id']],
    'bookstack_roles_create' => [['display_name' => 'string', 'description' => 'string', 'mfa_enforced' => 'boolean', 'external_auth_id' => 'string', 'permissions' => 'array'], ['display_name']],
    'bookstack_roles_update' => [['id' => 'integer', 'display_name' => 'string', 'description' => 'string', 'mfa_enforced' => 'boolean', 'external_auth_id' => 'string', 'permissions' => 'array'], ['id']],
    'bookstack_roles_delete' => [['id' => 'integer'], ['id']],
    'bookstack_search' => [['query' => 'string', 'page' => 'integer', 'count' => 'integer'], ['query']],
    'bookstack_search_book' => [['id' => 'integer', 'query' => 'string', 'page' => 'integer', 'count' => 'integer'], ['id', 'query']],
    'bookstack_search_chapter' => [['id' => 'integer', 'query' => 'string', 'page' => 'integer', 'count' => 'integer'], ['id', 'query']],
    'bookstack_shelves_create' => [['name' => 'string', 'description' => 'string', 'description_html' => 'string', 'tags' => 'array', 'image' => ['object', 'null'], 'books' => 'array'], ['name']],
    'bookstack_shelves_delete' => [['id' => 'integer'], ['id']],
    'bookstack_shelves_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_shelves_read' => [['id' => 'integer'], ['id']],
    'bookstack_shelves_update' => [['id' => 'integer', 'name' => 'string', 'description' => 'string', 'description_html' => 'string', 'tags' => 'array', 'image' => ['object', 'null'], 'books' => 'array'], ['id']],
    'bookstack_tags_names' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_tags_values_for_name' => [['name' => 'string', 'count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], ['name']],
    'bookstack_users_create' => [['name' => 'string', 'email' => 'string', 'external_auth_id' => 'string', 'language' => 'string', 'password' => 'string', 'roles' => 'array', 'send_invite' => 'boolean'], ['name', 'email']],
    'bookstack_users_delete' => [['id' => 'integer', 'migrate_ownership_id' => 'integer'], ['id']],
    'bookstack_users_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
    'bookstack_users_read' => [['id' => 'integer'], ['id']],
    'bookstack_users_update' => [['id' => 'integer', 'name' => 'string', 'email' => 'string', 'external_auth_id' => 'string', 'language' => 'string', 'password' => 'string', 'roles' => 'array'], ['id']],
    'bookstack_my_account_read' => [[], []],
    'bookstack_system_read' => [[], []],
    'bookstack_api_docs_read' => [[], []],
];
it('publishes the same closed schemas in each profile', function (string $profile): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $list = httpListTools($token, $profile);

    $schemas = profileToolSchemas($list);

    $expected = HTTP_EXPECTED_SCHEMAS;

    expect(array_keys($schemas))->toEqualCanonicalizing(array_keys($expected));

    foreach ($expected as $name => [$properties, $required]) {
        $schema = $schemas[$name] ?? [];
        expect($schema['type'] ?? null)->toBe('object')
            ->and($schema['additionalProperties'] ?? null)->toBeFalse()
            ->and($schema['required'] ?? [])->toBe($required)
            ->and(array_map(
                static fn (mixed $property): mixed => is_array($property) ? ($property['type'] ?? null) : null,
                Json::array($schema, 'properties'),
            ))->toBe($properties);
    }

    expectProfileNameAndDescriptionLimits($schemas);

    expectProfileCollectionSchemas($schemas);

    expectProfileAttachmentSchemas($schemas);
})->with('profiles');

it('matches a filtered page list with sort, count and offset for both accounts', function (string $profile): void {
    $fixtures = Fixtures::get();
    $arguments = [
        'count' => 1,
        'offset' => 0,
        'sort' => '-id',
        'filter' => ['book_id' => $fixtures->bookId(), 'name:like' => ' %test page '],
    ];

    foreach (['writer' => 'writer_only', 'second' => 'shared'] as $account => $firstPage) {
        $token = OAuth::token($account, OAuth::READ)->accessToken;
        foreach ([0, 1] as $offset) {
            $arguments['offset'] = $offset;
            $native = $fixtures->nativeReadAs($account, 'pages?' . http_build_query($arguments));
            $mcp = Mcp::result(Mcp::callTool($token, 'bookstack_pages_list', $arguments, $profile));
            $expectedPage = $offset === 0 ? $firstPage : ($account === 'writer' ? 'shared' : null);

            expect($native->status)->toBe(200)
                ->and(Json::get($native->json(), 'total'))->toBe($account === 'writer' ? 2 : 1)
                ->and(Json::get($native->json(), 'data.0.id'))->toBe($expectedPage === null ? null : $fixtures->pageId($expectedPage))
                ->and(Json::array($native->json(), 'data'))->toHaveCount($expectedPage === null ? 0 : 1)
                ->and(Json::get($mcp, 'isError'))->toBeFalse()
                ->and(Json::get($mcp, 'structuredContent'))->toBe($native->json());
        }
    }
})->with('profiles');

it('matches a filtered search and a page read at the same rights', function (string $profile): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('writer_only');
    $arguments = ['query' => ' {type:page} {in_name:Writer only test page} ', 'count' => 1];

    expectProfileReadRights($fixtures, $page, $arguments, $profile);
})->with('profiles');

it('refuses undeclared arguments and incorrect types in each profile', function (string $profile): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $cases = [
        ['bookstack_pages_read', ['id' => 1, 'count' => 1], 'no "count" argument'],
        ['bookstack_pages_read', ['id' => '1'], 'must be of type integer'],
        ['bookstack_pages_list', ['page' => 1], 'no "page" argument'],
        ['bookstack_pages_list', ['offset' => '1'], 'must be of type integer'],
        ['bookstack_pages_list', ['filter' => ['name' => ['nested']]], 'must be of type object'],
        ['bookstack_pages_list', ['filter' => []], 'must be of type object'],
        ['bookstack_pages_list', ['filter' => ['list']], 'must be of type object'],
        ['bookstack_search', ['query' => 'test', 'sort' => 'id'], 'no "sort" argument'],
        ['bookstack_search', ['query' => 1], 'must be of type string'],
        ['bookstack_search', [], '"query" argument is required'],
        ['bookstack_search_book', ['id' => '1', 'query' => 'test'], 'must be of type integer'],
        ['bookstack_search_chapter', ['id' => 1], '"query" argument is required'],
        ['bookstack_tags_names', ['name' => 'test'], 'no "name" argument'],
        ['bookstack_tags_values_for_name', [], '"name" argument is required'],
    ];

    foreach ($cases as [$name, $arguments, $message]) {
        $response = Mcp::callTool($token, $name, $arguments, $profile);
        $result = Mcp::result($response);
        expect(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::string($result, 'content.0.text'))->toContain($message);
    }
})->with('profiles');

it('refuses write arguments outside the closed schemas in each profile, before any BookStack call', function (string $profile): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $page = $fixtures->pageId('shared');
    $name = 'Refused write arguments ' . bin2hex(random_bytes(4));
    $before = $fixtures->nativeReadAs('writer', 'pages/' . $page)->json();
    $chapterId = $fixtures->chapterId();
    $chapterBefore = $fixtures->nativeReadAs('writer', 'chapters/' . $chapterId)->json();
    $cases = [...invalidProfilePageArguments($fixtures, $page, $name), ...invalidProfileChapterArguments($fixtures, $chapterId, $name)];

    foreach ($cases as [$tool, $arguments, $message]) {
        $response = Mcp::callTool($token, $tool, $arguments, $profile);
        $result = Mcp::result($response);
        expect(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::string($result, 'content.0.text'))->toContain($message)
            ->and($response->body)->not->toContain('BookStack returned');
    }

    expectInvalidWritesLeaveContent($fixtures, $page, $chapterId, $name, $before, $chapterBefore);
})->with('profiles');

/** @param array<string, array<array-key, mixed>> $schemas */
function expectProfileNameAndDescriptionLimits(array $schemas): void
{
    foreach (['bookstack_pages_create', 'bookstack_pages_update'] as $tool) {
        $summary = Json::array($schemas[$tool] ?? [], 'properties.changelog');
        expect([$summary['minLength'] ?? null, $summary['maxLength'] ?? null])->toBe([1, 180]);
    }

    // The native rules of the page name: required with at most 255 characters on create, at least 1 on update.
    $createName = Json::array($schemas['bookstack_pages_create'] ?? [], 'properties.name');
    $updateName = Json::array($schemas['bookstack_pages_update'] ?? [], 'properties.name');
    expect([$createName['minLength'] ?? null, $createName['maxLength'] ?? null])->toBe([null, 255])
        ->and([$updateName['minLength'] ?? null, $updateName['maxLength'] ?? null])->toBe([1, 255]);

    foreach (['chapters', 'books', 'shelves'] as $resource) {
        foreach (['create' => null, 'update' => 1] as $action => $minimum) {
            $properties = Json::array($schemas['bookstack_' . $resource . '_' . $action] ?? [], 'properties');

            expect([Json::get($properties, 'name.minLength'), Json::get($properties, 'name.maxLength')])->toBe([$minimum, 255])
                ->and(Json::get($properties, 'description.maxLength'))->toBe(1900)
                ->and(Json::get($properties, 'description_html.maxLength'))->toBe(2000);
        }
    }
}

/** @param array<string, array<array-key, mixed>> $schemas */
function expectProfileCollectionSchemas(array $schemas): void
{
    foreach (['chapters', 'books', 'shelves', 'pages'] as $resource) {
        foreach (['create', 'update'] as $action) {
            $tags = Json::array($schemas['bookstack_' . $resource . '_' . $action] ?? [], 'properties.tags.items');

            expect($tags['type'] ?? null)->toBe('object')
                ->and($tags['additionalProperties'] ?? null)->toBeFalse()
                ->and($tags['required'] ?? null)->toBe(['name'])
                ->and([Json::get($tags, 'properties.name.type'), Json::get($tags, 'properties.value.type')])->toBe(['string', 'string']);
        }
    }

    foreach (['create', 'update'] as $action) {
        expect(Json::get($schemas['bookstack_shelves_' . $action] ?? [], 'properties.books.items.type'))->toBe('integer');
    }

    foreach (['bookstack_pages_list', 'bookstack_chapters_list', 'bookstack_books_list', 'bookstack_shelves_list', 'bookstack_attachments_list'] as $tool) {
        $filter = Json::array($schemas[$tool] ?? [], 'properties.filter');
        expect($filter['minProperties'] ?? null)->toBe(1)
            ->and(Json::get($filter, 'additionalProperties.type'))->toBe(['string', 'number', 'boolean']);
    }
}

/** @param array<string, array<array-key, mixed>> $schemas */
function expectProfileAttachmentSchemas(array $schemas): void
{
    foreach (['create' => null, 'update' => 1] as $action => $minimum) {
        $properties = Json::array($schemas['bookstack_attachments_' . $action] ?? [], 'properties');
        $file = Json::array($properties, 'file');

        expect([Json::get($properties, 'name.minLength'), Json::get($properties, 'name.maxLength')])->toBe([$minimum, 255])
            ->and(Json::get($properties, 'link.maxLength'))->toBe(2000)
            ->and($file['additionalProperties'] ?? null)->toBeFalse()
            ->and($file['required'] ?? null)->toBe(['name', 'content_base64'])
            ->and([Json::get($file, 'properties.name.type'), Json::get($file, 'properties.content_base64.type')])->toBe(['string', 'string']);
    }
}

function expectUndeclaredMcpMethods(string $token, string $profile): void
{
    $undeclared = [
        'prompts/list' => [],
        'prompts/get' => ['name' => 'any_prompt'],
        'resources/list' => [],
        'resources/read' => ['uri' => 'file:///any'],
        'resources/templates/list' => [],
        'completion/complete' => [
            'ref' => ['type' => 'ref/prompt', 'name' => 'any_prompt'],
            'argument' => ['name' => 'any', 'value' => ''],
        ],
    ];

    $answers = [];
    foreach ($undeclared as $method => $params) {
        $body = httpRequest($token, $method, $params, $profile)->json();
        $answers[$method] = [Json::get($body, 'error.code'), Json::get($body, 'result')];
    }

    // JSON-RPC "Method not found", with no result.
    expect($answers)->toBe(array_fill_keys(array_keys($undeclared), [-32601, null]));
}

/** @param array{query: string, count: int} $arguments */
function expectProfileReadRights(Fixtures $fixtures, int $page, array $arguments, string $profile): void
{
    foreach (['writer', 'second', 'writer'] as $account) {
        $token = OAuth::token($account, OAuth::READ)->accessToken;
        $nativeRead = $fixtures->nativeReadAs($account, 'pages/' . $page);
        $read = Mcp::result(Mcp::callTool($token, 'bookstack_pages_read', ['id' => $page], $profile));
        $visible = $account === 'writer';

        expect($nativeRead->status)->toBe($visible ? 200 : 404)
            ->and(Json::get($read, 'isError'))->toBe(! $visible);

        if ($visible) {
            expect(Json::get($read, 'structuredContent'))->toBe($nativeRead->json());
        } else {
            expect(Json::string($read, 'content.0.text'))->toContain('BookStack returned HTTP 404')
                ->and(Json::get($read, 'structuredContent'))->toBeNull();
        }

        expectProfileSearchRights($fixtures, $account, $token, $arguments, $profile, $visible, $page);
    }
}

/** @return list<array{string, array<string, mixed>, string}> */
function invalidProfilePageArguments(Fixtures $fixtures, int $page, string $name): array
{
    $create = ['book_id' => $fixtures->bookId(), 'name' => $name, 'html' => '<p>Refused.</p>'];

    return [
        ['bookstack_pages_create', $create + ['tags' => [['value' => 'Test']]], 'The "name" field is required in the "tags" argument.'],
        ['bookstack_pages_create', $create + ['priority' => 1.5], '"priority" argument must be of type integer'],
        ['bookstack_pages_create', ['book_id' => (string) $fixtures->bookId()] + $create, 'must be of type integer'],
        ['bookstack_pages_create', ['book_id' => $fixtures->bookId(), 'html' => '<p>Refused.</p>'], '"name" argument is required'],
        ['bookstack_pages_update', ['id' => $page, 'book_id' => (string) $fixtures->secondBookId(), 'name' => $name], 'must be of type integer'],
        ['bookstack_pages_update', ['id' => $page, 'chapter_id' => (string) $fixtures->chapterId(), 'name' => $name], 'must be of type integer'],
        ['bookstack_pages_update', ['id' => $page, 'tags' => (object) [], 'name' => $name], 'must be of type array'],
        ['bookstack_pages_update', ['id' => $page, 'priority' => 1.5, 'name' => $name], '"priority" argument must be of type integer'],
        ['bookstack_pages_update', ['id' => (string) $page, 'name' => $name], 'must be of type integer'],
        ['bookstack_pages_update', ['name' => $name], '"id" argument is required'],
        ['bookstack_pages_delete', ['id' => $page, 'name' => $name], 'no "name" argument'],
        ['bookstack_pages_delete', ['id' => (string) $page], 'must be of type integer'],
        ['bookstack_pages_delete', [], '"id" argument is required'],
    ];
}

/** @return list<array{string, array<string, mixed>, string}> */
function invalidProfileChapterArguments(Fixtures $fixtures, int $chapterId, string $name): array
{
    $chapter = ['book_id' => $fixtures->bookId(), 'name' => $name];

    return [
        ['bookstack_chapters_create', ['name' => $name], '"book_id" argument is required'],
        ['bookstack_chapters_create', ['book_id' => $fixtures->bookId()], '"name" argument is required'],
        ['bookstack_chapters_create', $chapter + ['priority' => 1.5], '"priority" argument must be of type integer'],
        ['bookstack_chapters_create', $chapter + ['default_template_id' => 1.5], '"default_template_id" argument must be of type integer'],
        ['bookstack_chapters_create', $chapter + ['description' => 1], 'must be of type string'],
        ['bookstack_chapters_create', $chapter + ['tags' => ['name' => 'Kind']], 'must be of type array'],
        ['bookstack_chapters_create', $chapter + ['tags' => 'Kind'], 'must be of type array'],
        ['bookstack_chapters_create', $chapter + ['tags' => (object) []], 'must be of type array'],
        ['bookstack_chapters_create', $chapter + ['tags' => (object) [['name' => 'Kind']]], 'must be of type array'],
        ['bookstack_chapters_create', $chapter + ['tags' => [['value' => 'Test']]], 'The "name" field is required in the "tags" argument.'],
        ['bookstack_chapters_create', $chapter + ['tags' => [['name' => 'Kind', 'value' => 1]]], '"tags" argument must be of type array with the items'],
        ['bookstack_chapters_create', $chapter + ['tags' => [['name' => 'Kind', 'order' => 1]]], '"tags" argument must be of type array with the items'],
        ['bookstack_chapters_create', $chapter + ['tags' => [['Kind', 'Test']]], '"tags" argument must be of type array with the items'],
        ['bookstack_chapters_create', $chapter + ['tags' => ['Kind']], '"tags" argument must be of type array with the items'],
        ...invalidExistingChapterArguments($fixtures, $chapterId, $name),
    ];
}

/**
 * @param array<array-key, mixed> $before
 * @param array<array-key, mixed> $chapterBefore
 */
function expectInvalidWritesLeaveContent(Fixtures $fixtures, int $page, int $chapterId, string $name, array $before, array $chapterBefore): void
{
    $after = $fixtures->nativeReadAs('writer', 'pages/' . $page);
    $pages = $fixtures->nativeApi('GET', 'pages?' . http_build_query(['filter' => ['name' => $name]]));
    $chapterAfter = $fixtures->nativeReadAs('writer', 'chapters/' . $chapterId);
    $chapters = $fixtures->nativeApi('GET', 'chapters?' . http_build_query(['filter' => ['name' => $name]]));

    expect($after->status)->toBe(200)
        ->and($after->json())->toBe($before)
        ->and(Json::get($pages->json(), 'total'))->toBe(0)
        ->and($chapterAfter->status)->toBe(200)
        ->and($chapterAfter->json())->toBe($chapterBefore)
        ->and(Json::get($chapters->json(), 'total'))->toBe(0);
}

/** @return array<string, array<array-key, mixed>> */
function profileToolSchemas(HttpResponse $list): array
{
    $schemas = [];
    foreach (Json::array(Mcp::result($list), 'tools') as $tool) {
        expect($tool)->toBeArray();
        if (is_array($tool)) {
            $schemas[Json::string($tool, 'name')] = Json::array($tool, 'inputSchema');
        }
    }

    return $schemas;
}

/** @param array{query: string, count: int, page?: int} $arguments */
function expectProfileSearchRights(Fixtures $fixtures, string $account, string $token, array $arguments, string $profile, bool $visible, int $page): void
{
    foreach ([1, 2] as $number) {
        $arguments['page'] = $number;
        $native = $fixtures->nativeReadAs($account, 'search?' . http_build_query($arguments));
        $mcp = Mcp::result(Mcp::callTool($token, 'bookstack_search', $arguments, $profile));

        expect($native->status)->toBe(200)
            ->and(Json::get($native->json(), 'total'))->toBe($visible ? 1 : 0)
            ->and(Json::get($native->json(), 'data.0.id'))->toBe($visible && $number === 1 ? $page : null)
            ->and(Json::get($mcp, 'isError'))->toBeFalse()
            ->and(Json::get($mcp, 'structuredContent'))->toBe($native->json());
    }
}

/** @return list<array{string, array<string, mixed>, string}> */
function invalidExistingChapterArguments(Fixtures $fixtures, int $chapterId, string $name): array
{
    return [
        ['bookstack_chapters_update', ['id' => $chapterId, 'book_id' => (string) $fixtures->bookId()], 'must be of type integer'],
        ['bookstack_chapters_update', ['id' => $chapterId, 'tags' => [[]]], '"tags" argument must be of type array with the items'],
        ['bookstack_chapters_update', ['id' => $chapterId, 'tags' => (object) []], 'must be of type array'],
        ['bookstack_chapters_update', ['id' => $chapterId, 'tags' => (object) [['name' => 'Kind']]], 'must be of type array'],
        ['bookstack_chapters_update', ['id' => $chapterId, 'priority' => 1.5], '"priority" argument must be of type integer'],
        ['bookstack_chapters_update', ['id' => $chapterId, 'default_template_id' => 1.5], '"default_template_id" argument must be of type integer'],
        ['bookstack_chapters_update', ['name' => $name], '"id" argument is required'],
        ['bookstack_chapters_delete', ['id' => $chapterId, 'name' => $name], 'no "name" argument'],
        ['bookstack_chapters_delete', ['id' => (string) $chapterId], 'must be of type integer'],
        ['bookstack_chapters_read', ['id' => $chapterId, 'count' => 1], 'no "count" argument'],
        ['bookstack_chapters_list', ['filter' => []], 'must be of type object'],
        ['bookstack_chapters_list', ['filter' => (object) []], 'must be of type object'],
        ['bookstack_chapters_list', ['filter' => ['name' => ['nested']]], 'must be of type object'],
    ];
}
