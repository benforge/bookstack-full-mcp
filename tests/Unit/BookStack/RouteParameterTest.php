<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use Illuminate\JsonSchema\JsonSchema;

it('requires integer route IDs and advertises the four content types', function (): void {
    $types = [];
    $parameters = [];
    foreach (Catalog::entries() as $entry) {
        $schema = JsonSchema::object($entry->schema)->toArray();
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        preg_match_all('/\{([^}]+)\}/', $entry->operation->path, $names);
        foreach ($names[1] as $name) {
            $property = is_array($properties[$name] ?? null) ? $properties[$name] : [];
            if ($name === 'contentType') {
                expect($property['type'] ?? null)->toBe('string')
                    ->and($required)->toContain($name)
                    ->and($property['enum'] ?? null)->toEqualCanonicalizing(['book', 'bookshelf', 'chapter', 'page']);
                $types[] = $entry->operation->toolName;

                continue;
            }

            $parameters[$entry->operation->toolName . ' ' . $name] = [
                'type' => $property['type'] ?? null,
                'required' => in_array($name, $required, true),
            ];
        }
    }

    expect($types)->toBe(['bookstack_content_permissions_read', 'bookstack_content_permissions_update'])
        ->and($parameters)->toHaveCount(48)
        ->and(array_values(array_unique(array_map(json_encode(...), $parameters))))->toBe([json_encode(['type' => 'integer', 'required' => true])]);
});
