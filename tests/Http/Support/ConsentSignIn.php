<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use Closure;

final class ConsentSignIn
{
    public static function returnTo(Browser $browser, string $token, string $url): HttpResponse
    {
        $fixtures = Fixtures::get();
        $login = $browser->post($fixtures->baseUrl() . '/login', [
            '_token' => $token,
            'email' => $fixtures->email('writer'),
            'password' => $fixtures->password('writer'),
        ]);

        expect($login->status)->toBe(302);
        $back = (string) $login->header('Location');
        expect(strtok($back, '?'))->toBe(strtok($url, '?'))
            ->and(self::sortedQuery($back))->toBe(self::sortedQuery($url));

        return $browser->get($back);
    }

    /**
     * Runs the check with the public access of BookStack on, then restores the
     * setting. With public access, the "auth" group of BookStack lets a visitor
     * without an account through.
     *
     * @param Closure(): void $check
     */
    public static function withPublicAccess(Closure $check): void
    {
        $previous = Database::rows('settings', ['setting_key' => 'app-public'])[0]['value'] ?? null;
        Database::setting('app-public', 'true');

        try {
            $check();
        } finally {
            Database::setting('app-public', is_string($previous) ? $previous : null);
        }
    }

    /**
     * The query parameters of a URL, sorted by name. Laravel sorts them in the
     * URL that it keeps for the redirect after the sign-in.
     *
     * @return array<array-key, mixed>
     */
    private static function sortedQuery(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        ksort($query);

        return $query;
    }
}
