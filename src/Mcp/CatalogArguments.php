<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Support\Str;
use stdClass;

/**
 * Checks argument names, required fields, types and nested structures.
 * BookStack checks numeric limits and string lengths.
 */
final class CatalogArguments
{
    /**
     * @param array<array-key, mixed> $arguments
     * @param array<array-key, mixed> $schema
     */
    public static function refusal(array $arguments, array $schema): ?string
    {
        $properties = (array) ($schema['properties'] ?? []);
        $required = self::schemaArray($schema['required'] ?? null);
        $missing = self::missingRequired($arguments, $required, false);
        if ($missing !== null) {
            return sprintf('The "%s" argument is required.', $missing);
        }

        foreach ($arguments as $name => $value) {
            $refusal = self::refuseArgument($name, $value, $properties[$name] ?? null);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        // Laravel skips the length rules for a blank optional string.
        $summary = $arguments['changelog'] ?? null;
        if (is_string($summary) && ! in_array('changelog', $required, true) && Str::trim($summary) === '') {
            return 'Give a change summary.';
        }

        return null;
    }

    private static function refuseArgument(int|string $name, mixed $value, mixed $property): ?string
    {
        $type = is_array($property) ? ($property['type'] ?? null) : null;
        if (! is_array($property) || (! is_string($type) && ! is_array($type))) {
            return sprintf('The tool has no "%s" argument.', $name);
        }

        $label = is_string($type) ? $type : implode(' or ', array_filter($type, is_string(...)));
        if (! self::hasType($value, $type)) {
            return sprintf('The "%s" argument must be of type %s.', $name, $label);
        }

        return self::enumRefusal($name, $value, $property)
            ?? self::structureRefusal($name, $value, $property, $label);
    }

    /** @param array<array-key, mixed> $property */
    private static function enumRefusal(int|string $name, mixed $value, array $property): ?string
    {
        $allowed = $property['enum'] ?? null;
        if (! is_array($allowed) || in_array($value, $allowed, true)) {
            return null;
        }

        return sprintf('The "%s" argument must be one of: %s.', $name, implode(', ', array_filter($allowed, is_string(...))));
    }

    /** @param array<array-key, mixed> $property */
    private static function structureRefusal(int|string $name, mixed $value, array $property, string $label): ?string
    {
        if (self::matches($value, $property)) {
            return null;
        }

        $missing = self::missingField($value, $property);

        return $missing === null
            ? sprintf('The "%s" argument must be of type %s with the items or properties of its schema.', $name, $label)
            : sprintf('The "%s" field is required in the "%s" argument.', $missing, $name);
    }

    /** @param array<array-key, mixed> $schema */
    private static function missingField(mixed $value, array $schema): int|string|null
    {
        if (is_array($value)) {
            return self::missingInList($value, self::schemaArray($schema['items'] ?? null));
        }

        return $value instanceof stdClass ? self::missingInObject(get_object_vars($value), $schema) : null;
    }

    /**
     * @param array<array-key, mixed> $items
     * @param array<array-key, mixed> $schema
     */
    private static function missingInList(array $items, array $schema): int|string|null
    {
        foreach ($items as $item) {
            $missing = self::missingField($item, $schema);
            if ($missing !== null) {
                return $missing;
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $schema
     */
    private static function missingInObject(array $values, array $schema): int|string|null
    {
        $missing = self::missingRequired($values, self::schemaArray($schema['required'] ?? null), true);
        $properties = self::schemaArray($schema['properties'] ?? null);
        foreach ($values as $name => $item) {
            $property = $properties[$name] ?? null;
            $missing ??= is_array($property) ? self::missingField($item, $property) : null;
        }

        return $missing;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $required
     */
    private static function missingRequired(array $values, array $required, bool $numeric): int|string|null
    {
        foreach ($required as $name) {
            if ((is_string($name) || ($numeric && is_int($name))) && ! array_key_exists($name, $values)) {
                return $name;
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $schema */
    private static function matches(mixed $value, array $schema): bool
    {
        if (! self::hasType($value, $schema['type'] ?? null)) {
            return false;
        }

        if (is_array($value)) {
            return self::matchesItems($value, self::schemaArray($schema['items']));
        }

        return ! $value instanceof stdClass || self::matchesProperties(get_object_vars($value), $schema);
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $schema
     */
    private static function matchesItems(array $values, array $schema): bool
    {
        foreach ($values as $item) {
            if (! self::matches($item, $schema)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $schema
     */
    private static function matchesProperties(array $values, array $schema): bool
    {
        $minimum = $schema['minProperties'] ?? 0;
        if (is_int($minimum) && count($values) < $minimum) {
            return false;
        }

        $properties = self::schemaArray($schema['properties'] ?? null);
        $required = self::schemaArray($schema['required'] ?? null);
        $additional = $schema['additionalProperties'] ?? true;
        if (self::missingRequired($values, $required, true) !== null) {
            return false;
        }

        foreach ($values as $name => $item) {
            if (! self::matchesProperty($item, $properties[$name] ?? $additional)) {
                return false;
            }
        }

        return true;
    }

    private static function matchesProperty(mixed $value, mixed $property): bool
    {
        return $property !== false && (! is_array($property) || self::matches($value, $property));
    }

    /** @return array<array-key, mixed> */
    private static function schemaArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function hasType(mixed $value, mixed $type): bool
    {
        if (! is_array($type)) {
            return self::matchesType($value, $type);
        }

        foreach ($type as $one) {
            if (self::hasType($value, $one)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesType(mixed $value, mixed $type): bool
    {
        return match ($type) {
            'null' => $value === null,
            'integer' => is_int($value),
            'number' => self::isNumber($value),
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'object' => $value instanceof stdClass,
            'array' => is_array($value),
            default => false,
        };
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }
}
