<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The shared input fields of the catalog tools. */
final class CatalogFields
{
    /** @return array<string, Type> */
    public static function description(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->max(1900)->description('The description as plain text. Give this or description_html.'),
            'description_html' => $schema->string()->max(2000)->description('The description as HTML. This argument wins over description.'),
            'tags' => self::tags($schema),
        ];
    }

    public static function tags(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'name' => $schema->string()->description('The tag name.')->required(),
            'value' => $schema->string()->description('The tag value.'),
        ])->withoutAdditionalProperties())->description('On an update, this list replaces all tags. Omit this argument to keep the tags.');
    }
}
