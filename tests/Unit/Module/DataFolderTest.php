<?php

declare(strict_types=1);

use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\Module\InvalidSettings;

it('reports invalid JSON and leaves the settings file intact', function (): void {
    $data = new DataFolder(sys_get_temp_dir() . '/bsfm-' . bin2hex(random_bytes(12)));
    $data->createFolder();
    $file = $data->file(DataFolder::SETTINGS);

    try {
        $data->createOnce(DataFolder::SETTINGS, '{');
        expect(fn () => $data->settings())->toThrow(InvalidSettings::class, 'the settings file is not valid JSON')
            ->and(file_get_contents($file))->toBe('{');
    } finally {
        unlink($file);
        rmdir($data->path);
    }
});

it('tells the administrator how to create a missing encryption key', function (): void {
    $data = new DataFolder(sys_get_temp_dir() . '/bsfm-' . bin2hex(random_bytes(12)));

    expect(fn () => $data->encryptionKey())
        ->toThrow(InvalidSettings::class, 'the encryption key is missing; run "php artisan bookstack-full-mcp:install"');
});
