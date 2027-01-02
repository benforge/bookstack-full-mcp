<?php

declare(strict_types=1);

/*
 * Builds the module folder for one BookStack host.
 *
 * The folder holds the module files, the distributed code of src/ and a
 * vendor folder with only the production packages that the host does not
 * provide. The packages of the host are declared as replaced, so Composer
 * keeps the versions of the host lock file and installs nothing over them.
 * The development tools of the repository are never installed.
 *
 * The default build installs the release lock. Refresh it for PHP 8.3 with
 * php scripts/build-module.php <bookstack-folder> --refresh-lock.
 * The lowest and latest CI modes use the real PHP platform of the job.
 *
 * Usage: php scripts/build-module.php <bookstack-folder> <output-folder> [locked|lowest|latest]
 */

$argv ??= [];
$resolution = $argv[3] ?? 'locked';

if (count($argv) < 3 || count($argv) > 4 || ! in_array($resolution, ['locked', 'lowest', 'latest'], true)) {
    fwrite(STDERR, "Usage: php scripts/build-module.php <bookstack-folder> <output-folder> [locked|lowest|latest]\n");
    exit(2);
}

[, $host, $output] = $argv;
$repository = dirname(__DIR__);

/** @return array<array-key, mixed> */
function readManifest(string $file): array
{
    $input = file_get_contents($file);
    $manifest = $input === false ? null : json_decode($input, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest)) {
        throw new RuntimeException("Cannot read the manifest at $file.");
    }

    return $manifest;
}

/** @return array{name: string, version: string} */
function packageIdentity(mixed $package): array
{
    if (! is_array($package) || ! is_string($package['name'] ?? null) || ! is_string($package['version_normalized'] ?? null)) {
        throw new RuntimeException('An installed host package has no name or version.');
    }

    return ['name' => $package['name'], 'version' => $package['version_normalized']];
}

/** @param array<string, string> $constraints */
function addConstraints(array &$constraints, mixed $declarations, string $version): void
{
    foreach (is_array($declarations) ? $declarations : [] as $name => $constraint) {
        if (! is_string($name) || ! is_string($constraint)) {
            throw new RuntimeException('Invalid replace or provide constraint in the host manifest.');
        }

        $constraints[$name] = $constraint === 'self.version' ? $version : $constraint;
    }
}

$installed = readManifest($host . '/vendor/composer/installed.json');
$manifest = readManifest($repository . '/composer.json');

if (($installed['dev'] ?? false) !== false) {
    fwrite(STDERR, "The host has development packages. Install it with \"composer install --no-dev\".\n");
    exit(2);
}

$packages = $installed['packages'] ?? null;
if (! is_array($packages)) {
    throw new RuntimeException('The host manifest has no installed package list.');
}

$replace = [];
$provide = [];

foreach ($packages as $package) {
    $identity = packageIdentity($package);
    $replace[$identity['name']] = $identity['version'];
    addConstraints($replace, is_array($package) ? ($package['replace'] ?? null) : null, $identity['version']);
    addConstraints($provide, is_array($package) ? ($package['provide'] ?? null) : null, $identity['version']);
}

foreach (['name', 'description', 'license', 'require', 'autoload'] as $field) {
    if (! array_key_exists($field, $manifest)) {
        throw new RuntimeException("The repository manifest has no $field.");
    }
}

$moduleManifest = [
    'name' => $manifest['name'],
    'description' => $manifest['description'],
    'type' => 'project',
    'license' => $manifest['license'],
    'require' => $manifest['require'],
    'replace' => $replace,
    'provide' => $provide,
    'autoload' => $manifest['autoload'],
    'config' => [
        'allow-plugins' => false,
        'optimize-autoloader' => true,
        'sort-packages' => true,
    ],
    'minimum-stability' => 'stable',
];

if ($resolution === 'locked') {
    $moduleManifest['config']['platform'] = ['php' => '8.3.0'];
}

$json = json_encode($moduleManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

function createFolder(string $path): void
{
    if (! mkdir($path, 0755, true)) {
        throw new RuntimeException("Cannot create $path.");
    }
}

function copyTree(string $from, string $to): void
{
    if (is_dir($from)) {
        createFolder($to);

        $entries = scandir($from);
        if ($entries === false) {
            throw new RuntimeException("Cannot list $from.");
        }

        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                copyTree($from . '/' . $entry, $to . '/' . $entry);
            }
        }

        return;
    }

    if (! copy($from, $to)) {
        throw new RuntimeException("Cannot copy $from to $to.");
    }
}

function referenceVersion(string $repository): string
{
    $version = readManifest($repository . '/tests/Fixtures/bookstack-api.json')['version'] ?? null;
    if (! is_string($version) || $version === '') {
        throw new RuntimeException('Missing BookStack reference version.');
    }

    return $version;
}

$release = $repository . '/release';
$refresh = $output === '--refresh-lock';
if ($refresh) {
    $reference = referenceVersion($repository);
    if ($resolution !== 'locked') {
        throw new RuntimeException('Refresh the lock with the reference version and the release platform.');
    }

    if (trim((string) file_get_contents($host . '/version')) !== $reference) {
        throw new RuntimeException("Expected BookStack $reference for the release lock.");
    }

    $output = $release;
    if (! is_dir($output)) {
        createFolder($output);
    }
} else {
    if (is_dir($output)) {
        fwrite(STDERR, "The output folder exists already: $output\n");
        exit(2);
    }

    createFolder($output);

    foreach (['bookstack-module.json', 'functions.php', 'templates'] as $entry) {
        copyTree($repository . '/module/' . $entry, $output . '/' . $entry);
    }

    copyTree($repository . '/src', $output . '/src');
    copyTree($repository . '/LICENSE', $output . '/LICENSE');
}

$install = $resolution === 'locked' && ! $refresh;
if ($install) {
    foreach (['composer.lock', 'composer.json'] as $file) {
        if (! is_file($release . '/' . $file) || ! copy($release . '/' . $file, $output . '/' . $file)) {
            throw new RuntimeException("Cannot copy $release/$file.");
        }
    }

    // Compatibility jobs test the release unchanged on another BookStack version.
    if (
        trim((string) file_get_contents($host . '/version')) === referenceVersion($repository)
        && file_get_contents($output . '/composer.json') !== $json
    ) {
        throw new RuntimeException('The release manifest differs from the reference host or repository. Refresh the release lock.');
    }
} elseif (file_put_contents($output . '/composer.json', $json) !== strlen($json)) {
    throw new RuntimeException("Cannot write $output/composer.json.");
}

$flags = match ($resolution) {
    'lowest' => ' --prefer-lowest --prefer-stable',
    'latest' => ' --prefer-stable',
    default => $refresh ? ' --no-install' : '',
};
echo "Module Composer resolution: $resolution\n";

$command = sprintf(
    'cd %s && composer %s --no-dev --no-interaction --no-progress --no-plugins --no-scripts%s 2>&1',
    escapeshellarg($output),
    $install ? 'install' : 'update',
    $flags,
);

passthru($command, $exit);

if ($exit !== 0) {
    fwrite(STDERR, "Composer could not prepare the module packages.\n");
    exit(1);
}

echo $refresh ? "Updated $release/composer.lock\n" : "Module built in $output\n";
