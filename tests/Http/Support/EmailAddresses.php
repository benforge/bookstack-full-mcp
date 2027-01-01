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
}
