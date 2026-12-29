<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use Illuminate\JsonSchema\JsonSchema;

// The gateway puts each route parameter in the path as an integer. It relies
// on the argument check of each tool, which refuses a missing or other value.
it('gives each route parameter of the catalog as a required integer argument', function (): void {
    $parameters = [];
    foreach (Catalog::entries() as $entry) {
        $schema = JsonSchema::object($entry->schema)->toArray();
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        preg_match_all('/\{([^}]+)\}/', $entry->operation->path, $names);
        foreach ($names[1] as $name) {
            $property = is_array($properties[$name] ?? null) ? $properties[$name] : [];
            $parameters[$entry->operation->toolName . ' ' . $name] = [
                'type' => $property['type'] ?? null,
                'required' => in_array($name, $required, true),
            ];
        }
    }

    expect($parameters)->toHaveCount(48)
        ->and(array_values(array_unique(array_map(json_encode(...), $parameters))))->toBe([json_encode(['type' => 'integer', 'required' => true])]);
});
