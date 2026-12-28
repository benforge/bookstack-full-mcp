<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use DomainException;

final class PageText
{
    public static function replace(string $source, string $find, string $content): string
    {
        $start = strpos($source, $find);
        if ($find === '' || $start === false || $start !== strrpos($source, $find)) {
            throw new DomainException('The text must occur exactly once.');
        }

        return substr_replace($source, $content, $start, strlen($find));
    }

    public static function checkIncludes(string $before, string $after): void
    {
        if (self::includes($before) !== self::includes($after)) {
            throw new DomainException('The change would modify page includes.');
        }
    }

    /** @return list<string> */
    private static function includes(string $source): array
    {
        preg_match_all('/{{\s*@[^}]*}}/', $source, $matches);

        return $matches[0];
    }
}
