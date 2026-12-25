<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The common BookStack operations for books and shelves. */
final class OrganizationCatalog
{
    /**
     * @param 'books'|'shelves' $path
     * @param 'book'|'shelf' $entity
     * @return list<CatalogEntry>
     */
    public static function entries(string $path, string $entity): array
    {
        return [
            self::listEntries($path, $entity),
            self::readEntry($path, $entity),
            self::createEntry($path, $entity),
            self::updateEntry($path, $entity),
            self::deleteEntry($path, $entity),
        ];
    }

    /** @param 'book'|'shelf' $entity */
    private static function listEntries(string $path, string $entity): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_' . $path . '_' . 'list', 'GET', $path),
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
        );
    }

    /** @param 'book'|'shelf' $entity */
    private static function readEntry(string $path, string $entity): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_' . $path . '_' . 'read', 'GET', $path . '/{id}'),
            'Read a ' . $entity,
            'Read a BookStack ' . $entity . ' and its visible contents.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The ' . $entity . ' ID.')->required(),
            ],
        );
    }

    /** @param 'book'|'shelf' $entity */
    private static function createEntry(string $path, string $entity): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_' . $path . '_' . 'create', 'POST', $path),
            'Create a ' . $entity,
            'Create a BookStack ' . $entity . ' with the rights of the signed-in account.',
            Scopes::WRITE,
            readOnly: false,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'name' => $schema->string()->max(255)->description('The ' . $entity . ' name.')->required(),
                ...self::organizationFields($schema, $entity),
            ],
        );
    }

    /** @param 'book'|'shelf' $entity */
    private static function updateEntry(string $path, string $entity): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_' . $path . '_' . 'update', 'PUT', $path . '/{id}'),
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
        );
    }

    /** @param 'book'|'shelf' $entity */
    private static function deleteEntry(string $path, string $entity): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_' . $path . '_' . 'delete', 'DELETE', $path . '/{id}'),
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
        );
    }

    /**
     * @param 'book'|'shelf' $entity
     * @return array<string, Type>
     */
    private static function organizationFields(JsonSchema $schema, string $entity): array
    {
        $fields = [
            ...CatalogFields::description($schema),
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
}
