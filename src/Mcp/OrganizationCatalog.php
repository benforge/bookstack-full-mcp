<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The common BookStack operations for books and shelves. */
final class OrganizationCatalog
{
    /**
     * @param 'books'|'shelves' $path
     * @param 'book'|'shelf' $entity
     *
     * @return list<CatalogEntry>
     */
    public static function entries(string $path, string $entity): array
    {
        $tools = new CrudCatalog($path, $entity);

        return [
            $tools->listing('items', '{"name:like": "%guide%"}'),
            $tools->read('Read a BookStack ' . $entity . ' and its visible contents.'),
            $tools->create('Create a BookStack ' . $entity . ' with the rights of the signed-in account.', static fn (JsonSchema $schema): array => [
                'name' => $schema->string()->max(255)->description('The ' . $entity . ' name.')->required(),
                ...self::organizationFields($schema, $entity),
            ], ['image']),
            $tools->update('Update a BookStack ' . $entity . ' with the rights of the signed-in account.', static fn (JsonSchema $schema): array => [
                'name' => $schema->string()->min(1)->max(255)->description('The new ' . $entity . ' name.'),
                ...self::organizationFields($schema, $entity),
            ], ['image']),
            $tools->delete($entity === 'shelf'
                ? 'Send a BookStack shelf to the recycle bin. Its books remain available.'
                : 'Send a BookStack book, its chapters, and its pages to the recycle bin.'),
        ];
    }

    /**
     * @param 'book'|'shelf' $entity
     *
     * @return array<string, Type>
     */
    private static function organizationFields(JsonSchema $schema, string $entity): array
    {
        $fields = [
            ...CatalogFields::description($schema),
            'image' => CatalogFields::file($schema, 'The cover image: a JPEG, PNG, GIF, WebP or AVIF file. Give null to remove the cover image on an update.')->nullable(),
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
