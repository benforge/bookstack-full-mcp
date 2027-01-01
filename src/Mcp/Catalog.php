<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\AccountLookup;
use BookStackFullMcp\Tools\Export;
use BookStackFullMcp\Tools\ExportFamily;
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
            ...PageCatalog::entries(),
            ...self::exports(ExportFamily::Page, 'Export one BookStack page'),
            ...ChapterCatalog::entries(),
            ...self::exports(ExportFamily::Chapter, 'Export one BookStack chapter and its visible pages'),
            ...OrganizationCatalog::entries('books', 'book'),
            ...self::exports(ExportFamily::Book, 'Export one BookStack book with its visible chapters and pages'),
            ...OrganizationCatalog::entries('shelves', 'shelf'),
            ...AttachmentCatalog::entries(),
            ...CommentCatalog::entries(),
            ...ImageCatalog::entries(),
            ...RevisionCatalog::entries(),
            self::searchEntry(),
            self::searchEntry('book'),
            self::searchEntry('chapter'),
            ...self::tagEntries(),
            ...RecycleBinCatalog::entries(),
            ...ContentPermissionCatalog::entries(),
            ...ImportCatalog::entries(),
            self::myAccountEntry(),
            ...UserCatalog::entries(),
            self::auditLogEntry(),
            ...RoleCatalog::entries(),
            ...SystemCatalog::entries(),
        ];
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

    private static function myAccountEntry(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_my_account_read', 'GET', 'my-account', accountLookup: AccountLookup::OwnAccount),
            'Read your account',
            'Read the ID and name of the signed-in account. Use them to find your own content, for example your comments and replies, or the items that you own.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (): array => [],
        );
    }

    private static function auditLogEntry(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_audit_log_list', 'GET', 'audit-log'),
            'List audit log entries',
            'List BookStack audit events with user details and IP addresses. ' . AdminAccess::requires('Manage app settings', 'Manage users') . ' Filter or sort by id, type, detail, user_id, loggable_id, loggable_type, ip, or created_at.',
            Scopes::ADMIN,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => CatalogFields::listing($schema, 'audit log entries', '{"type": "page_update"}'),
        );
    }

    /** @return list<CatalogEntry> */
    private static function tagEntries(): array
    {
        return [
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
     *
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
     * The five native exports of a page, a chapter or a book.
     *
     * @return list<CatalogEntry>
     */
    private static function exports(ExportFamily $family, string $action): array
    {
        $entity = $family->value;
        $labels = [
            [ExportFormat::Html, 'HTML'],
            [ExportFormat::Markdown, 'Markdown'],
            [ExportFormat::Pdf, 'PDF'],
            [ExportFormat::PlainText, 'plain text'],
            [ExportFormat::Zip, 'ZIP'],
        ];

        return array_map(static fn (array $label): CatalogEntry => new CatalogEntry(
            (new Export($family, $label[0]))->operation(),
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
}
