<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\AuthorizationLock;
use BookStackFullMcp\Tests\Http\Support\BenchError;
use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\CimdCache;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\OAuth;

it('keeps failures that a mutant can cause separate from bench errors', function (string $source, Closure $run): void {
    expect($run)->toThrow(function (RuntimeException $error) use ($source): void {
        expect(basename($error->getFile()))->toBe($source)
            ->and($error)->not->toBeInstanceOf(BenchError::class);
    });
})->with([
    'missing client metadata' => ['CimdCache.php', fn () => CimdCache::expiresAt(Fixtures::get()->cimdClientId('absent.json'))],
    'refused login' => ['Browser.php', fn () => Browser::signedIn('absent')],
    'no code after denied consent' => ['OAuth.php', function (): void {
        $url = OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']], Fixtures::get()->preregisteredClient());
        $response = OAuth::authorize('writer', $url, 'deny')->response;
        expect($response->locationQuery()['error'] ?? null)->toBe('access_denied');
        OAuth::callback($response);
    }],
    'no request at the code lock' => ['AuthorizationLock.php', fn () => AuthorizationLock::waitForCodes(1)],
]);
