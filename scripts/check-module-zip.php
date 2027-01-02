<?php

declare(strict_types=1);

/*
 * Checks a module ZIP before it is installed or kept as a release candidate.
 *
 * 1. Measures the ZIP as the installer of BookStack v26.12.1 does: the sum of
 *    the uncompressed sizes of all entries. The installer refuses a sum over
 *    50 × 1024² bytes (ThemeModuleZip::getContentsSize() and
 *    InstallModuleCommand).
 * 2. Checks that all entries are in one top folder, with a
 *    bookstack-module.json that the installer accepts.
 * 3. Refuses local files of a developer or a build host (.env, auth.json,
 *    .git), and each file that contains a text given with --forbid. The
 *    error gives the number of the text, never the text.
 *
 * On success, it writes the measure as JSON to the standard output.
 *
 * Usage: php scripts/check-module-zip.php <zip-file> [--forbid <text>]...
 */

const LIMIT_BYTES = 50 * 1024 * 1024;

const LOCAL_FILES = ['.env', 'auth.json'];

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/** @return list<array{string, string}> */
function packageVersions(ZipArchive $zip, string $path): array
{
    $data = json_decode((string) $zip->getFromName($path), true);
    if (! is_array($data) || ! is_array($data['packages'] ?? null) || ! array_is_list($data['packages'])) {
        fail("Missing or invalid package list in $path.");
    }

    $versions = [];
    foreach ($data['packages'] as $package) {
        if (! is_array($package) || ! is_string($package['name'] ?? null) || ! is_string($package['version'] ?? null)) {
            fail("Invalid package in $path.");
        }

        $versions[] = [$package['name'], $package['version']];
    }

    sort($versions);

    return $versions;
}

$arguments = array_slice($argv ?? [], 1);
$file = array_shift($arguments);
$forbidden = [];

while ($arguments !== []) {
    $option = array_shift($arguments);
    $text = array_shift($arguments);

    if ($option !== '--forbid' || $text === null || $text === '') {
        fwrite(STDERR, "Usage: php scripts/check-module-zip.php <zip-file> [--forbid <text>]...\n");
        exit(2);
    }

    $forbidden[] = $text;
}

if ($file === null) {
    fwrite(STDERR, "Usage: php scripts/check-module-zip.php <zip-file> [--forbid <text>]...\n");
    exit(2);
}

$zip = new ZipArchive();

if ($zip->open($file, ZipArchive::RDONLY) !== true) {
    fail("Cannot open the ZIP file $file.");
}

$total = 0;
$files = 0;
$names = [];

for ($index = 0; $index < $zip->numFiles; $index++) {
    $stat = $zip->statIndex($index);

    if ($stat === false) {
        fail("Cannot read the entry $index of the ZIP file.");
    }

    $total += $stat['size'];
    $names[] = $stat['name'];

    if (! str_ends_with($stat['name'], '/')) {
        $files++;
    }
}

if ($total > LIMIT_BYTES) {
    fail(sprintf(
        'The ZIP file has %d uncompressed bytes, over the limit of %d bytes of the BookStack installer.',
        $total,
        LIMIT_BYTES,
    ));
}

$manifestName = null;

foreach ($names as $name) {
    if (preg_match('#^[^/]+/bookstack-module\.json$#', $name) === 1) {
        $manifestName = $name;
    }
}

if ($manifestName === null) {
    fail('The ZIP file has no bookstack-module.json in a top folder.');
}

$folder = dirname($manifestName);

foreach ($names as $index => $name) {
    if (! str_starts_with($name, $folder . '/') || str_contains('/' . $name . '/', '/../')) {
        fail("The entry $name is outside the module folder $folder/.");
    }

    $parts = explode('/', $name);

    if (in_array('.git', $parts, true) || in_array(end($parts), LOCAL_FILES, true)) {
        fail("The entry $name is a local file.");
    }

    if ($forbidden === [] || str_ends_with($name, '/')) {
        continue;
    }

    $content = $zip->getFromIndex($index);

    if ($content === false) {
        fail("Cannot read the entry $name.");
    }

    foreach ($forbidden as $number => $text) {
        if (str_contains($content, $text)) {
            fail(sprintf('The entry %s contains forbidden text %d.', $name, $number + 1));
        }
    }
}

$manifest = json_decode((string) $zip->getFromName($manifestName), true);

// The same rules as BookStack\Theming\ThemeModule::fromJson().
if (
    ! is_array($manifest)
    || ! is_string($manifest['name'] ?? null) || $manifest['name'] === ''
    || ! is_string($manifest['description'] ?? null)
    || ! is_string($manifest['version'] ?? null)
    || preg_match('/^v?\d+\.\d+\.\d+(-.*)?$/', $manifest['version']) !== 1
) {
    fail("The $manifestName file needs a name, a description and a semantic version.");
}

$locked = packageVersions($zip, $folder . '/composer.lock');
if (packageVersions($zip, $folder . '/vendor/composer/installed.json') !== $locked) {
    fail('vendor/composer/installed.json differs from composer.lock.');
}

$zip->close();

echo json_encode([
    'folder' => $folder,
    'name' => $manifest['name'],
    'version' => $manifest['version'],
    'files' => $files,
    'uncompressed_bytes' => $total,
    'limit_bytes' => LIMIT_BYTES,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
