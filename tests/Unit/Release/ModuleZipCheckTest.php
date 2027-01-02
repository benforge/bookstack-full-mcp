<?php

declare(strict_types=1);

/*
 * scripts/check-module-zip.php measures a module ZIP as the BookStack
 * installer does: the sum of the uncompressed sizes of all entries. The
 * installer of BookStack v26.12.1 refuses a sum over 50 × 1024² bytes.
 */

const MODULE_ZIP_LIMIT = 50 * 1024 * 1024;

const MODULE_ZIP_MANIFEST = '{"name": "BookStack Full MCP", "description": "Test module", "version": "v0.1.0"}';

/**
 * Packs the entries into a ZIP file in a new private folder. An integer
 * gives a file of this size with only zero bytes, a string gives the content.
 *
 * @param array<string, int<0, max>|string> $entries
 */
function moduleZipFile(array $entries): string
{
    $folder = sys_get_temp_dir() . '/bsfm-zip-check-' . bin2hex(random_bytes(6));
    mkdir($folder, 0700);
    $file = $folder . '/module.zip';
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE);

    foreach ($entries as $name => $content) {
        if (is_string($content)) {
            $zip->addFromString($name, $content);

            continue;
        }

        $source = $folder . '/' . bin2hex(random_bytes(6));
        $handle = fopen($source, 'wb');

        if ($handle === false || !ftruncate($handle, $content) || !fclose($handle)) {
            throw new RuntimeException('Cannot write ' . $source);
        }

        $zip->addFile($source, $name);
    }

    $zip->close();

    return $file;
}

function removeModuleZipFile(string $file): void
{
    $folder = dirname($file);

    $entries = glob($folder . '/*');

    foreach ($entries === false ? [] : $entries as $entry) {
        unlink($entry);
    }

    rmdir($folder);
}

/**
 * Runs the check on a ZIP with these entries, then removes the ZIP.
 *
 * @param array<string, int<0, max>|string> $entries
 * @param list<string> $arguments
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function checkModuleZip(array $entries, array $arguments = []): array
{
    $file = moduleZipFile($entries);

    try {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/check-module-zip.php', $file, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot run the check.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    } finally {
        removeModuleZipFile($file);
    }
}

it('accepts a module ZIP of exactly 50 × 1024² uncompressed bytes and reports its measure', function (): void {
    $result = checkModuleZip([
        'bookstack-full-mcp/bookstack-module.json' => MODULE_ZIP_MANIFEST,
        'bookstack-full-mcp/composer.lock' => '{"packages":[]}',
        'bookstack-full-mcp/vendor/composer/installed.json' => '{"packages":[]}',
        'bookstack-full-mcp/data.bin' => MODULE_ZIP_LIMIT - strlen(MODULE_ZIP_MANIFEST) - 2 * strlen('{"packages":[]}'),
    ]);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and(json_decode($result['stdout'], true))->toBe([
            'folder' => 'bookstack-full-mcp',
            'name' => 'BookStack Full MCP',
            'version' => 'v0.1.0',
            'files' => 4,
            'uncompressed_bytes' => MODULE_ZIP_LIMIT,
            'limit_bytes' => MODULE_ZIP_LIMIT,
        ]);
});

it('refuses a module ZIP of one byte more than 50 × 1024² uncompressed bytes', function (): void {
    $result = checkModuleZip([
        'bookstack-full-mcp/bookstack-module.json' => MODULE_ZIP_MANIFEST,
        'bookstack-full-mcp/a.bin' => MODULE_ZIP_LIMIT / 2,
        'bookstack-full-mcp/b.bin' => MODULE_ZIP_LIMIT / 2 + 1 - strlen(MODULE_ZIP_MANIFEST),
    ]);

    expect($result['exit'])->toBe(1)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->toContain('52428801 uncompressed bytes')
        ->toContain('limit of 52428800 bytes');
});

it('refuses entries outside the module folder', function (): void {
    $result = checkModuleZip([
        'bookstack-full-mcp/bookstack-module.json' => MODULE_ZIP_MANIFEST,
        'other/file.php' => '<?php',
    ]);

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('other/file.php is outside the module folder bookstack-full-mcp/');
});

it('refuses a module ZIP without the metadata that the BookStack installer needs', function (string $manifest): void {
    $result = checkModuleZip(['bookstack-full-mcp/bookstack-module.json' => $manifest]);

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('bookstack-module.json');
})->with([
    'no version' => '{"name": "BookStack Full MCP", "description": "Test module"}',
    'bad version' => '{"name": "BookStack Full MCP", "description": "Test module", "version": "0.1"}',
    'no JSON' => 'name: BookStack Full MCP',
]);

it('refuses local files of a developer or a build host', function (string $entry): void {
    $result = checkModuleZip([
        'bookstack-full-mcp/bookstack-module.json' => MODULE_ZIP_MANIFEST,
        'bookstack-full-mcp/' . $entry => 'local',
    ]);

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('bookstack-full-mcp/' . $entry . ' is a local file');
})->with(['.env', 'vendor/auth.json', '.git/config']);

it('refuses a file that contains a forbidden text, and does not show the text', function (): void {
    $result = checkModuleZip([
        'bookstack-full-mcp/bookstack-module.json' => MODULE_ZIP_MANIFEST,
        'bookstack-full-mcp/vendor/composer/paths.php' => "<?php return '/home/builder/work/module';",
    ], ['--forbid', '/srv/other', '--forbid', '/home/builder/work']);

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('bookstack-full-mcp/vendor/composer/paths.php contains forbidden text 2');
    expect($result['stderr'])->not->toContain('/home/builder');
});

it('refuses a module ZIP whose installed packages differ from its lock', function (string $packages): void {
    $result = checkModuleZip([
        'bookstack-full-mcp/bookstack-module.json' => MODULE_ZIP_MANIFEST,
        'bookstack-full-mcp/composer.lock' => '{"packages":[{"name":"a/b","version":"1.0"}]}',
        'bookstack-full-mcp/vendor/composer/installed.json' => '{"packages":' . $packages . '}',
    ]);

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('installed.json differs from composer.lock');
})->with([
    'wrong version' => '[{"name":"a/b","version":"1.1"}]',
    'different package' => '[{"name":"c/d","version":"1.0"}]',
    'missing package' => '[]',
    'extra package' => '[{"name":"a/b","version":"1.0"},{"name":"c/d","version":"1.0"}]',
]);
