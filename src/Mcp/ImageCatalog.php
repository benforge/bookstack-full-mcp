<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\BookStack\ImageContent;
use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

final class ImageCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('images', 'image', 'image-gallery');

        return [
            $tools->listing('images', '{"uploaded_to": 1, "type": "gallery"}'),
            $tools->read(
                'Read the details, URLs and markup of a visible gallery image or drawing. Use bookstack_images_read_data for the file.',
            ),
            $tools->create(
                'Add an image or drawing to the gallery of a page you can edit.',
                self::createFields(...),
                ['image'],
            ),
            $tools->update(
                'Rename a gallery image or drawing, replace its file with one of the same extension, or do both.',
                self::fields(...),
                ['image'],
            ),
            $tools->delete(
                'Delete an image or drawing and its thumbnails permanently. Pages that use it can show broken links.',
            ),
            self::data(false),
            self::data(true),
        ];
    }

    /** @return array<string, Type> */
    private static function createFields(JsonSchema $schema): array
    {
        $fields = self::fields($schema);
        $fields['image']->required();

        return [
            'type' => $schema->string()
                ->enum(['gallery', 'drawio'])
                ->description('Use gallery for a regular image or drawio for a PNG with embedded diagram data.')->required(),
            'uploaded_to' => $schema->integer()
                ->description('The ID of the page for this image.')
                ->required(),
            ...$fields,
        ];
    }

    /** @return array<string, Type> */
    private static function fields(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(180)->description('The image name. On creation, the file name is the default.'),
            'image' => CatalogFields::file($schema, 'A JPEG, PNG, APNG, GIF, WebP or AVIF file within the BookStack upload limit.'),
        ];
    }

    private static function data(bool $byUrl): CatalogEntry
    {
        return new CatalogEntry(
            new Operation(
                $byUrl
                    ? 'bookstack_images_read_data_for_url'
                    : 'bookstack_images_read_data',
                'GET',
                $byUrl ? ImageContent::BY_URL : ImageContent::BY_ID,
            ),
            $byUrl ? 'Read an image by URL' : 'Read an image by ID',
            $byUrl
                ? 'Read a visible gallery image, drawing, book or shelf cover, avatar, or site logo from BookStack, up to 1048576 bytes.'
                : 'Read a visible BookStack gallery image or drawing as image content, up to 1048576 bytes.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => $byUrl
                ? ['url' => $schema->string()->description('The full image URL from this BookStack instance.')->required()]
                : ['id' => $schema->integer()->description('The image ID.')->required()],
        );
    }
}
