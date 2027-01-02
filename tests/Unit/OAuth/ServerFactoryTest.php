<?php

declare(strict_types=1);

use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\OAuth\ClientResolver;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\League\ClientRepository;
use BookStackFullMcp\OAuth\League\ServerFactory;
use BookStackFullMcp\OAuth\ResourceContext;
use Defuse\Crypto\Key;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Grant\AbstractGrant;

/*
 * League gives a refresh token a lifetime of one calendar month when the
 * server sets none. In a month of 30 days, this is the same as 30 days, so an
 * HTTP check of the stored expiry cannot see the difference on every date.
 */
it('gives the refresh tokens of the code grant and of the refresh grant a lifetime of 30 days', function (string $grant): void {
    $folder = sys_get_temp_dir() . '/bsfm-server-factory-' . bin2hex(random_bytes(6));
    mkdir($folder, 0700);
    $data = new DataFolder($folder);
    $data->createOnce(DataFolder::ENCRYPTION_KEY, Key::createNewRandomKey()->saveToAsciiSafeString());

    // The grant store needs the account check of BookStack, which the unit
    // tests do not load. This check does not call the store.
    $store = (new ReflectionClass(GrantStore::class))->newInstanceWithoutConstructor();

    try {
        $context = new ResourceContext();
        $server = ServerFactory::make($data, new ClientRepository(new ClientResolver($data, $context)), $store, $context);
    } finally {
        unlink($data->file(DataFolder::ENCRYPTION_KEY));
        rmdir($folder);
    }

    $grants = (new ReflectionProperty(AuthorizationServer::class, 'enabledGrantTypes'))->getValue($server);
    $enabled = is_array($grants) ? $grants[$grant] ?? null : null;
    $lifetime = $enabled instanceof AbstractGrant ? (new ReflectionProperty(AbstractGrant::class, 'refreshTokenTTL'))->getValue($enabled) : null;

    expect($lifetime)->toBeInstanceOf(DateInterval::class)
        ->and($lifetime instanceof DateInterval ? $lifetime->format('%y years %m months %d days %h:%i:%s') : null)->toBe('0 years 0 months 30 days 0:0:0');
})->with(['the code grant' => ['authorization_code'], 'the refresh grant' => ['refresh_token']]);
