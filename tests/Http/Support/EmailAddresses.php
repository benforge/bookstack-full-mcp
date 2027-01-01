<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/** Finds email addresses in a response of the module. */
final class EmailAddresses
{
    /**
     * The email addresses of the BookStack accounts that the text contains,
     * and the other strings of the text that have the form of an address.
     *
     * @return list<string>
     */
    public static function in(string $text): array
    {
        $found = [];

        foreach (Database::rows('users') as $user) {
            $email = $user['email'] ?? null;
            if (is_string($email) && $email !== '' && str_contains(strtolower($text), strtolower($email))) {
                $found[] = $email;
            }
        }

        preg_match_all('/[^\s"\'<>@]+@[^\s"\'<>@]+\.[a-z]{2,}/i', $text, $shaped);

        return array_values(array_unique([...$found, ...$shaped[0]]));
    }

    /**
     * The dot-separated paths of the string values of the data that contain
     * the text, for example "users.0.name".
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    public static function fields(array $data, string $text, string $prefix = ''): array
    {
        $paths = [];

        foreach ($data as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value)) {
                $paths = [...$paths, ...self::fields($value, $text, $path . '.')];
            } elseif (is_string($value) && str_contains($value, $text)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
