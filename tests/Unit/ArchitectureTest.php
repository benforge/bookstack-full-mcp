<?php

declare(strict_types=1);

use BookStackFullMcp\Http\AuthorizeController;
use Pest\Preset;

arch('PHP preset', function (): void {
    (new Preset())->php();
});

arch('Security preset', function (): void {
    (new Preset())->security()->ignoring('unserialize');

    // Only the consent controller restores an allowlisted request from the session.
    expect('unserialize')->toOnlyBeUsedIn(AuthorizeController::class);
});
