<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Installation;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;
use Illuminate\Filesystem\Filesystem;

const HTTP_MODULE_TABLES = ['full_mcp_access_tokens', 'full_mcp_auth_codes', 'full_mcp_authorizations', 'full_mcp_refresh_tokens'];

it('creates no table at boot and installs the schema with an explicit and idempotent step', function (): void {
    $installation = Installation::get();

    expect($installation->tablesBeforeInstall())->toBe([])
        ->and($installation->firstInstallOutput())->toContain('created table full_mcp_auth_codes')
        ->toContain('created table full_mcp_access_tokens')
        ->toContain('created table full_mcp_refresh_tokens')
        ->toContain('created table full_mcp_authorizations')
        ->toContain('created encryption key')
        ->toContain('created settings')
        ->and($installation->secondInstallOutput())->toContain('kept settings')
        ->toContain('kept encryption key')
        ->and(Database::moduleTables())->toBe(HTTP_MODULE_TABLES);
    expect($installation->secondInstallOutput())->not->toContain('created');
});

it('writes an empty disabled_tool_families list and no client list in new settings, and keeps settings without the key', function (): void {
    $file = Installation::get()->dataPath() . '/settings.json';
    $original = (string) file_get_contents($file);
    $instance = Fixtures::get()->instancePath();

    try {
        unlink($file);
        $created = Script::run('install-step.sh', [$instance]);
        $written = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        file_put_contents($file, $original);
        $kept = Script::run('install-step.sh', [$instance]);
        $unchanged = (string) file_get_contents($file);
    } finally {
        file_put_contents($file, $original);
    }

    expect($created)->toContain('created settings')
        ->and($written)->toBeArray()->toHaveKey('disabled_tool_families', [])
        ->and($original)->not->toContain('disabled_tool_families')
        ->and($kept)->toContain('kept settings')
        ->and($unchanged)->toBe($original);
    expect($written)->not->toHaveKey('client_metadata_origins');
    expect($written)->not->toHaveKey('native_client_ids');
});

it('keeps the module data outside the module folder, with private file modes', function (): void {
    $installation = Installation::get();
    $data = $installation->dataPath();

    expect(str_starts_with($data, $installation->moduleFolder()))->toBeFalse()
        ->and(fileperms($data) & 0777)->toBe(0700)
        ->and(fileperms($data . '/encryption.key') & 0777)->toBe(0600)
        ->and(fileperms($data . '/settings.json') & 0777)->toBe(0600);
});

it('boots with the route cache state of this run', function (): void {
    $cached = is_file(Fixtures::get()->instancePath() . '/bootstrap/cache/routes-v7.php');

    expect($cached)->toBe(Fixtures::get()->routesCached())
        ->and(Mcp::initialize(OAuth::token('writer', OAuth::READ)->accessToken, Mcp::CURRENT)->status)->toBe(200);
});

it('keeps the lock file of the host and installs only the packages that the host does not provide', function (): void {
    $installation = Installation::get();
    $moduleVendor = $installation->installedPackages($installation->moduleFolder());
    $hostVendor = $installation->installedPackages(Fixtures::get()->instancePath());

    expect(hash_file('sha256', Fixtures::get()->instancePath() . '/composer.lock'))->toBe($installation->baseLockHash())
        ->and(array_keys($moduleVendor))->toContain('laravel/mcp', 'league/oauth2-server')
        ->and($moduleVendor['laravel/mcp'] ?? null)->toBe('v1.4.0')
        ->and($moduleVendor['league/oauth2-server'] ?? null)->toBe('9.5.0')
        ->and(array_intersect(array_keys($moduleVendor), array_keys($hostVendor)))->toBe([]);
    $packageNames = array_keys($moduleVendor);
    expect($packageNames)->not->toContain('pestphp/pest');
    expect($packageNames)->not->toContain('phpstan/phpstan');
    expect($packageNames)->not->toContain('rector/rector');
});

/**
 * Runs the install step with another APP_URL. The environment of the process
 * comes before the .env file of BookStack.
 *
 * @param array<string, string> $environment
 *
 * @return array{int, string} the exit code and the output
 */
function httpInstallWith(string $appUrl, array $environment = []): array
{
    $variables = '';
    foreach (['APP_URL' => $appUrl] + $environment as $name => $value) {
        $variables .= $name . '=' . escapeshellarg($value) . ' ';
    }

    exec('cd ' . escapeshellarg(Fixtures::get()->instancePath()) . ' && ' . $variables . 'php artisan bookstack-full-mcp:install 2>&1', $lines, $status);

    return [$status, implode("\n", $lines)];
}

/**
 * The tables whose name starts with the prefix.
 *
 * @return list<string>
 */
function httpTablesWithPrefix(string $prefix): array
{
    $statement = Database::pdo()->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE ?');
    $statement->execute([Fixtures::get()->database()['name'], str_replace('_', '\\_', $prefix) . '%']);

    return array_values(array_filter($statement->fetchAll(PDO::FETCH_COLUMN), is_string(...)));
}

it('refuses to install with a plain HTTP APP_URL outside loopback, and creates nothing', function (string $appUrl): void {
    $data = Installation::get()->dataPath();
    $aside = $data . '.aside';
    $prefix = 'bsfm_refused_' . bin2hex(random_bytes(3)) . '_';
    rename($data, $aside);

    try {
        [$status, $output] = httpInstallWith($appUrl, ['DB_TABLE_PREFIX' => $prefix]);
        $folder = file_exists($data);
        $tables = httpTablesWithPrefix($prefix);
    } finally {
        // The step must create nothing. Remove what a defect creates, so
        // that the next tests keep the data and the tables of the instance.
        (new Filesystem())->deleteDirectory($data);
        rename($aside, $data);
        foreach (httpTablesWithPrefix($prefix) as $table) {
            Database::pdo()->exec('DROP TABLE `' . $table . '`');
        }
    }

    expect($status)->not->toBe(0)
        ->and($output)->toContain('APP_URL must use HTTPS')
        ->and($folder)->toBeFalse()
        ->and($tables)->toBe([]);
    expect($output)->not->toContain('created');
})->with([
    'public host' => 'http://bookstack.example.test',
    'other loopback address' => 'http://127.0.0.2:8080',
    'host that starts with localhost' => 'http://localhost.example.test',
]);

it('installs as before with an HTTPS APP_URL or a plain HTTP loopback APP_URL', function (string $appUrl): void {
    [$status, $output] = httpInstallWith($appUrl);

    expect($status)->toBe(0)
        ->and($output)->toContain('kept settings')
        ->toContain('kept encryption key')
        ->toContain('kept table full_mcp_authorizations');
    expect($output)->not->toContain('APP_URL');
})->with([
    'HTTPS' => 'https://bookstack.example.test',
    'HTTPS in capitals' => 'HTTPS://BOOKSTACK.EXAMPLE.TEST/wiki',
    'localhost' => 'http://localhost',
    '127.0.0.1' => 'http://127.0.0.1:8080',
    '::1' => 'http://[::1]:8080/wiki',
]);

it('fails the install step with a diagnostic when disabled_tool_families is a JSON object', function (string $families): void {
    $file = Installation::get()->dataPath() . '/settings.json';
    $original = (string) file_get_contents($file);
    $settings = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($settings));
    unset($settings['disabled_tool_families']);
    $json = rtrim(json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "}\n");

    try {
        file_put_contents($file, $json . ',"disabled_tool_families": ' . $families . "}\n");
        [$status, $output] = httpInstallWith('https://bookstack.example.test');
    } finally {
        file_put_contents($file, $original);
    }

    expect($status)->toBe(1)
        ->and($output)->toContain('Invalid BookStack Full MCP settings: disabled_tool_families is not a list of family names. The allowed names are: ')
        ->toContain('pages');
    expect($output)->not->toContain('kept encryption key');
})->with([
    'an empty object' => ['{}'],
    'an object with the keys of a list' => ['{"0": "users", "1": "write"}'],
    'an object with a property name starting with NUL' => ['{"\\u0000x": 1}'],
]);
