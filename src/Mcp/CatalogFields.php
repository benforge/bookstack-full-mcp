<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The shared input fields of the catalog tools. */
final class CatalogFields
{
    /** @return array<string, Type> */
    public static function listing(JsonSchema $schema, string $items, string $filterExample): array
    {
        return [
            'count' => $schema->integer()->description('The maximum number of ' . $items . ' to return.'),
            'offset' => $schema->integer()->description('The number of ' . $items . ' to skip.'),
            'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
            'filter' => $schema->object()->description('BookStack filters, for example ' . $filterExample . '. Omit this argument for no filter.'),
        ];
    }

    /** @return array<string, Type> */
    public static function description(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->max(1900)->description('The description as plain text. Give this or description_html.'),
            'description_html' => $schema->string()->max(2000)->description('The description as HTML. This argument wins over description.'),
            'tags' => self::tags($schema),
        ];
    }

    public static function file(JsonSchema $schema, string $description): Type
    {
        return $schema->object([
            'name' => $schema->string()->description('The file name with its extension, for example report.pdf.')->required(),
            'content_base64' => $schema->string()->description('The file content in standard base64 with padding, without line breaks. The decoded file can have up to 1048576 bytes.')->required(),
        ])->withoutAdditionalProperties()->description($description);
    }

    public static function priority(JsonSchema $schema): Type
    {
        return $schema->integer()->description('The requested sort priority. BookStack can recalculate it.');
    }

    public static function tags(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'name' => $schema->string()->description('The tag name.')->required(),
            'value' => $schema->string()->description('The tag value.'),
        ])->withoutAdditionalProperties())->description('On an update, this list replaces all tags. Omit this argument to keep the tags.');
    }
}
