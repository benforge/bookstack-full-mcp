<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * A signed-in BookStack browser session with its own cookie jar.
 */
final class Browser
{
    /**
     * @var array<string, self>
     */
    private static array $sessions = [];

    private function __construct(private readonly CookieJar $cookies)
    {
    }

    public static function anonymous(): self
    {
        return new self(new CookieJar());
    }

    public static function signedIn(string $user): self
    {
        if (isset(self::$sessions[$user])) {
            return self::$sessions[$user];
        }

        $fixtures = Fixtures::get();
        $browser = self::anonymous();
        $form = $browser->get($fixtures->baseUrl() . '/login');
        $token = Html::csrfToken($form->body);

        $login = $browser->post($fixtures->baseUrl() . '/login', [
            '_token' => $token,
            'email' => $fixtures->email($user),
            'password' => $fixtures->password($user),
        ]);

        if ($login->status !== 302 || str_contains($login->header('Location') ?? '', '/login')) {
            throw new RuntimeException(sprintf('Login failed for the %s account (HTTP %d).', $user, $login->status));
        }

        return self::$sessions[$user] = $browser;
    }

    public static function forget(string $user): void
    {
        unset(self::$sessions[$user]);
    }

    public function get(string $url): HttpResponse
    {
        return Http::send('GET', $url, ['Accept' => 'text/html'], null, $this->cookies);
    }

    /**
     * @param array<string, string> $fields
     */
    public function post(string $url, array $fields): HttpResponse
    {
        return Http::send('POST', $url, ['Accept' => 'text/html'], $fields, $this->cookies);
    }

    public function submit(Form $form): HttpResponse
    {
        return $this->post($form->action, $form->fields);
    }
}
