<?php

declare(strict_types=1);

use BookStackFullMcp\Module\InvalidSettings;
use BookStackFullMcp\Module\Settings;

it('rejects a client name in place of a client record', function (): void {
    expect(fn (): Settings => Settings::fromArray(['clients' => ['desktop']]))
        ->toThrow(InvalidSettings::class, 'each client needs its own non-empty client_id');
});
