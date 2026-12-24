<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\ExportFormat;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * The closed registry for tools/list and tools/call.
 */
final class Catalog
{
    /**
     * @return list<CatalogEntry>
     */
    public static function entries(): array
    {
        return [
            new CatalogEntry(
                new Operation('bookstack_pages_list', 'GET', 'pages'),
                'List pages',
                'List BookStack pages visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'count' => $schema->integer()->description('The maximum number of pages to return.'),
                    'offset' => $schema->integer()->description('The number of pages to skip.'),
                    'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
                    'filter' => $schema->object()->description('BookStack filters, for example {"book_id": 1, "name:like": "%guide%"}. Omit this argument for no filter.'),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_pages_read', 'GET', 'pages/{id}'),
                'Read a page',
                'Read one BookStack page with the rights of the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The page ID.')->required(),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_pages_create', 'POST', 'pages'),
                'Create a page',
                'Create one BookStack page in a book or a chapter, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'book_id' => $schema->integer()->description('The ID of the parent book. Give this or chapter_id.'),
                    'chapter_id' => $schema->integer()->description('The ID of the parent chapter. Give this or book_id.'),
                    'name' => $schema->string()->max(255)->description('The page name.')->required(),
                    'html' => $schema->string()->description('The page content as HTML. Give this or markdown.'),
                    'markdown' => $schema->string()->description('The page content as Markdown. Give this or html.'),
                    'tags' => self::tags($schema),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_pages_update', 'PUT', 'pages/{id}'),
                'Update a page',
                'Update the name or the content of one BookStack page, or move it to another book or chapter, with the rights of the signed-in account. The page keeps its ID.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The page ID.')->required(),
                    'book_id' => $schema->integer()->description('The ID of a new parent book. The page moves to the top level of this book.'),
                    'chapter_id' => $schema->integer()->description('The ID of a new parent chapter. The page moves into this chapter. This argument wins over book_id.'),
                    'name' => $schema->string()->min(1)->max(255)->description('The new page name.'),
                    'html' => $schema->string()->description('The new page content as HTML.'),
                    'markdown' => $schema->string()->description('The new page content as Markdown.'),
                    'tags' => self::tags($schema),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_pages_delete', 'DELETE', 'pages/{id}'),
                'Delete a page',
                'Send one BookStack page to the recycle bin, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The page ID.')->required(),
                ],
            ),
            ...self::exports('pages', 'page', 'Export one BookStack page'),
            new CatalogEntry(
                new Operation('bookstack_chapters_list', 'GET', 'chapters'),
                'List chapters',
                'List BookStack chapters visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'count' => $schema->integer()->description('The maximum number of chapters to return.'),
                    'offset' => $schema->integer()->description('The number of chapters to skip.'),
                    'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
                    'filter' => $schema->object()->description('BookStack filters, for example {"book_id": 1, "name:like": "%guide%"}. Omit this argument for no filter.'),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_read', 'GET', 'chapters/{id}'),
                'Read a chapter',
                'Read one BookStack chapter and the list of its visible pages, with the rights of the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The chapter ID.')->required(),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_create', 'POST', 'chapters'),
                'Create a chapter',
                'Create one BookStack chapter in a book, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'book_id' => $schema->integer()->description('The ID of the parent book.')->required(),
                    'name' => $schema->string()->max(255)->description('The chapter name.')->required(),
                    ...self::descriptionFields($schema),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_update', 'PUT', 'chapters/{id}'),
                'Update a chapter',
                'Update the fields or the tags of one BookStack chapter, or move it with its pages to another book, with the rights of the signed-in account. The chapter keeps its ID.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The chapter ID.')->required(),
                    'book_id' => $schema->integer()->description('The ID of a new parent book. The chapter moves to this book with its pages.'),
                    'name' => $schema->string()->min(1)->max(255)->description('The new chapter name.'),
                    ...self::descriptionFields($schema),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_delete', 'DELETE', 'chapters/{id}'),
                'Delete a chapter',
                'Send one BookStack chapter and its pages to the recycle bin, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The chapter ID.')->required(),
                ],
            ),
            ...self::exports('chapters', 'chapter', 'Export one BookStack chapter and its visible pages'),
            ...self::organizationEntries('books', 'book'),
            ...self::exports('books', 'book', 'Export one BookStack book with its visible chapters and pages'),
            ...self::organizationEntries('shelves', 'shelf'),
            self::searchEntry(),
            self::searchEntry('book'),
            self::searchEntry('chapter'),
            new CatalogEntry(
                new Operation('bookstack_tags_names', 'GET', 'tags/names'),
                'List tag names',
                'List tag names and usage counts on content visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => self::tagListingArguments($schema, 'name'),
            ),
            new CatalogEntry(
                new Operation('bookstack_tags_values_for_name', 'GET', 'tags/values-for-name'),
                'List values for a tag name',
                'List values and usage counts for one tag name on content visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'name' => $schema->string()->description('The full tag name.')->required(),
                    ...self::tagListingArguments($schema, 'value'),
                ],
            ),
        ];
    }

    /** @param 'book'|'chapter'|null $scope */
    private static function searchEntry(?string $scope = null): CatalogEntry
    {
        $tool = $scope === null ? 'bookstack_search' : 'bookstack_search_' . $scope;
        $path = $scope === null ? 'search' : 'search/' . $scope . '/{id}';

        return new CatalogEntry(
            new Operation($tool, 'GET', $path),
            $scope === null ? 'Search BookStack' : 'Search within a ' . $scope,
            $scope === null
                ? 'Search the content visible to the signed-in account.'
                : 'Search the visible contents of one BookStack ' . $scope . '.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                ...($scope === null ? [] : ['id' => $schema->integer()->description('The ' . $scope . ' ID.')->required()]),
                'query' => $schema->string()->description('A BookStack search query. Include filters in the query, for example guide {type:page}.')->required(),
                'page' => $schema->integer()->min(1)->description('The result page, starting at 1.'),
                'count' => $schema->integer()->min(1)->max(100)->description('The maximum number of results per page.'),
            ],
        );
    }

    /**
     * @param 'name'|'value' $filterField
     * @return array<string, Type>
     */
    private static function tagListingArguments(JsonSchema $schema, string $filterField): array
    {
        return [
            'count' => $schema->integer()->description('The maximum number of results to return.'),
            'offset' => $schema->integer()->description('The number of results to skip.'),
            'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
            'filter' => $schema->object()->description('Filter the ' . $filterField . ' field, for example {"' . $filterField . ':like": "Guide%"}.'),
        ];
    }

    /**
     * @param 'books'|'shelves' $path
     * @param 'book'|'shelf' $entity
     * @return list<CatalogEntry>
     */
    private static function organizationEntries(string $path, string $entity): array
    {
        $prefix = 'bookstack_' . $path . '_';
        $itemPath = $path . '/{id}';

        return [
            new CatalogEntry(
                new Operation($prefix . 'list', 'GET', $path),
                'List ' . $path,
                'List BookStack ' . $path . ' visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'count' => $schema->integer()->description('The maximum number of items to return.'),
                    'offset' => $schema->integer()->description('The number of items to skip.'),
                    'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
                    'filter' => $schema->object()->description('BookStack filters, for example {"name:like": "%guide%"}. Omit this argument for no filter.'),
                ],
            ),
            new CatalogEntry(
                new Operation($prefix . 'read', 'GET', $itemPath),
                'Read a ' . $entity,
                'Read a BookStack ' . $entity . ' and its visible contents.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The ' . $entity . ' ID.')->required(),
                ],
            ),
            new CatalogEntry(
                new Operation($prefix . 'create', 'POST', $path),
                'Create a ' . $entity,
                'Create a BookStack ' . $entity . ' with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'name' => $schema->string()->max(255)->description('The ' . $entity . ' name.')->required(),
                    ...self::organizationFields($schema, $entity),
                ],
            ),
            new CatalogEntry(
                new Operation($prefix . 'update', 'PUT', $itemPath),
                'Update a ' . $entity,
                'Update a BookStack ' . $entity . ' with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The ' . $entity . ' ID.')->required(),
                    'name' => $schema->string()->min(1)->max(255)->description('The new ' . $entity . ' name.'),
                    ...self::organizationFields($schema, $entity),
                ],
            ),
            new CatalogEntry(
                new Operation($prefix . 'delete', 'DELETE', $itemPath),
                'Delete a ' . $entity,
                $entity === 'shelf'
                    ? 'Send a BookStack shelf to the recycle bin. Its books remain available.'
                    : 'Send a BookStack book, its chapters, and its pages to the recycle bin.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The ' . $entity . ' ID.')->required(),
                ],
            ),
        ];
    }

    /**
     * @param 'book'|'shelf' $entity
     * @return array<string, Type>
     */
    private static function organizationFields(JsonSchema $schema, string $entity): array
    {
        $fields = [
            ...self::descriptionFields($schema),
            'image' => $schema->union(['null'])->description('Give null to remove the cover image on an update.'),
        ];

        if ($entity === 'shelf') {
            $fields['books'] = $schema->array()->items($schema->integer())
                ->description('The book IDs in shelf order. On update, omit this list to keep the links. A list replaces links to visible books only.');
        } else {
            $fields['default_template_id'] = $schema->integer()->nullable()
                ->description('The ID of a visible page template for the book. Give null to clear the default template.');
        }

        return $fields;
    }

    /** @return array<string, Type> */
    private static function descriptionFields(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->max(1900)->description('The description as plain text. Give this or description_html.'),
            'description_html' => $schema->string()->max(2000)->description('The description as HTML. This argument wins over description.'),
            'tags' => self::tags($schema),
        ];
    }

    private static function tags(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'name' => $schema->string()->description('The tag name.')->required(),
            'value' => $schema->string()->description('The tag value.'),
        ])->withoutAdditionalProperties())->description('On an update, this list replaces all tags. Omit this argument to keep the tags.');
    }

    /**
     * The five native exports of a page, a chapter or a book.
     *
     * @param 'pages'|'chapters'|'books' $path
     * @param 'page'|'chapter'|'book' $entity
     * @return list<CatalogEntry>
     */
    private static function exports(string $path, string $entity, string $action): array
    {
        $labels = [
            [ExportFormat::Html, 'HTML'],
            [ExportFormat::Markdown, 'Markdown'],
            [ExportFormat::Pdf, 'PDF'],
            [ExportFormat::PlainText, 'plain text'],
            [ExportFormat::Zip, 'ZIP'],
        ];

        return array_map(static fn (array $label): CatalogEntry => new CatalogEntry(
            new Operation('bookstack_' . $path . '_export_' . $label[0]->value, 'GET', $path . '/{id}/export/' . $label[0]->value, $label[0]),
            'Export a ' . $entity . ' as ' . $label[1],
            $action . ' as ' . $label[1] . ' with the rights of the signed-in account.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The ' . $entity . ' ID.')->required(),
            ],
        ), $labels);
    }

    public static function find(string $toolName): ?CatalogEntry
    {
        foreach (self::entries() as $entry) {
            if ($entry->operation->toolName === $toolName) {
                return $entry;
            }
        }

        return null;
    }
}
