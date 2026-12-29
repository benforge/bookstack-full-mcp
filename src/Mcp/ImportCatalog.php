<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The ZIP import tools exported by the BookStack API. BookStack requires the
 * permission to import content for each tool. When the import runs, it also
 * requires the permission to create each kind of content that the ZIP file
 * holds: books, chapters, pages, and the images and attachments of pages.
 */
final class ImportCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('imports', 'import');

        return [
            $tools->listing('imports', '{"type": "book"}'),
            $tools->read('Read one pending ZIP import with the rights of the signed-in account. The details field gives the book, chapter or page that the import adds, and its contents.'),
            self::upload(),
            self::run(),
            $tools->delete('Delete one pending ZIP import permanently, with the rights of the signed-in account. BookStack deletes the import and its ZIP file. The recycle bin does not keep it.'),
        ];
    }

    private static function upload(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_imports_create', 'POST', 'imports'),
            'Upload an import',
            'Upload a portable ZIP export of a BookStack book, chapter or page as a pending import, with the rights of the signed-in account. BookStack checks the ZIP file and its data.json file. The decoded file can have up to 1048576 bytes. Run the import to add its content.',
            Scopes::WRITE,
            readOnly: false,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'file' => CatalogFields::file($schema, 'The portable ZIP export to import.')->required(),
            ],
            uploads: ['file'],
        );
    }

    private static function run(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_imports_run', 'POST', 'imports/{id}'),
            'Run an import',
            'Run one pending ZIP import with the rights of the signed-in account. BookStack adds the book, chapter or page with its contents, gives the new item, and removes the import and its ZIP file. A chapter import needs parent_type book. A page import needs parent_type book or chapter. Both need parent_id. This requires the permission to create each kind of content that the ZIP file holds: books, chapters and pages, and the images and attachments of its pages. A chapter or page needs the permission to create it in the parent. A book import needs All for Create on Chapters if the book has chapters, and Own or All for Create on Pages if the book has pages, directly or in its chapters.',
            Scopes::WRITE,
            readOnly: false,
            destructive: true,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The import ID.')->required(),
                'parent_type' => $schema->string()->enum(['book', 'chapter'])->description('The type of the parent of an imported chapter or page.'),
                'parent_id' => $schema->integer()->description('The ID of the book or chapter that gets an imported chapter or page.'),
            ],
        );
    }
}
