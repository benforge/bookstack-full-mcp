<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The attachment tools exported by the BookStack API: files and links on pages. */
final class AttachmentCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('attachments', 'attachment');

        return [
            $tools->listing('attachments', '{"uploaded_to": 1, "name:like": "%report%"}'),
            $tools->read('Read one BookStack attachment with the rights of the signed-in account. For a file, the content field gives the file in base64, up to 1048576 bytes. For a link, it gives the link.'),
            $tools->create('Attach a file or a link to one BookStack page, with the rights of the signed-in account.', self::createFields(...), ['file']),
            $tools->update('Update the name, the file or the link of one BookStack attachment, or move it to another page, with the rights of the signed-in account. The attachment keeps its ID.', self::updateFields(...), ['file']),
            $tools->delete('Delete one BookStack attachment and its file permanently, with the rights of the signed-in account. The recycle bin does not keep it.'),
        ];
    }

    /** @return array<string, Type> */
    private static function createFields(JsonSchema $schema): array
    {
        return [
            'uploaded_to' => $schema->integer()->description('The ID of the page that gets the attachment.')->required(),
            'name' => $schema->string()->max(255)->description('The attachment name.')->required(),
            'file' => CatalogFields::file($schema, 'The file to attach. Give this or link.'),
            'link' => $schema->string()->max(2000)->description('The web link to attach. Give this or file.'),
        ];
    }

    /** @return array<string, Type> */
    private static function updateFields(JsonSchema $schema): array
    {
        return [
            'uploaded_to' => $schema->integer()->description('The ID of a new page. The attachment moves to this page.'),
            'name' => $schema->string()->min(1)->max(255)->description('The new attachment name.'),
            'file' => CatalogFields::file($schema, 'A new file. It replaces the file or the link of the attachment.'),
            'link' => $schema->string()->max(2000)->description('A new web link. It replaces the file or the link of the attachment.'),
        ];
    }
}
