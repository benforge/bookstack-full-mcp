<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use Closure;
use RuntimeException;

/** The disabled_tool_families setting of the installed module. */
final class DisabledFamilies
{
    /**
     * Runs a check with the given disabled_tool_families in the settings of
     * the installed module, or without the key when the list is null. The
     * settings come back when the check ends.
     *
     * @param list<string>|null $families
     */
    public static function with(?array $families, Closure $check): void
    {
        $file = Installation::get()->dataPath() . '/settings.json';
        $original = (string) file_get_contents($file);
        $settings = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($settings)) {
            throw new RuntimeException('The module settings are not a JSON object.');
        }

        unset($settings['disabled_tool_families']);

        if ($families !== null) {
            $settings['disabled_tool_families'] = $families;
        }

        file_put_contents($file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        try {
            $check();
        } finally {
            file_put_contents($file, $original);
        }
    }
}
