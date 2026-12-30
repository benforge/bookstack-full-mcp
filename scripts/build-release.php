<?php

declare(strict_types=1);

/*
 * Builds the release ZIP of the module for one BookStack host, with its
 * evidence.
 *
 * 1. Refuses a Git working tree with changes, so the ZIP comes from one commit.
 * 2. Extracts the tracked files of this commit with "git archive". The next
 *    steps use only this copy, so ignored and untracked files of the working
 *    tree never go into the ZIP. The scripts of these steps and composer.json
 *    also come from the commit.
 * 3. Builds the module folder with build-module.php and packs it with
 *    zip-folder.php. Git searches no repository above the output folder, so
 *    Composer gives the module the same root version in a Git checkout and
 *    outside Git. Git reads GIT_CEILING_DIRECTORIES as a list separated by
 *    PATH_SEPARATOR, so the script refuses an output folder whose real path
 *    holds this separator, before it writes a file.
 * 4. Checks the ZIP with check-module-zip.php: the size limit of the BookStack
 *    installer, the module metadata, and no path of the build (repository,
 *    host and output folders).
 * 5. Writes these files to the output folder, and release.json to the
 *    standard output:
 *    - bookstack-full-mcp-<version>.zip, the release ZIP;
 *    - SHA256SUMS, for "sha256sum -c SHA256SUMS";
 *    - release.json: module version, Git SHA, BookStack version, ZIP name,
 *      bytes and SHA-256, uncompressed bytes and limit.
 *
 * Usage: php scripts/build-release.php <bookstack-folder> <output-folder> [locked|lowest|latest]
 */

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * Gives the real path that a folder gets when mkdir() makes it.
 */
function futurePath(string $path): string
{
    $missing = '';

    while (! file_exists($path)) {
        $missing = '/' . basename($path) . $missing;
        $path = dirname($path);
    }

    return resolveFolder($path) . $missing;
}

function resolveFolder(string $path): string
{
    $resolved = realpath($path);
    if ($resolved === false) {
        fail("Cannot resolve $path.");
    }

    return $resolved;
}

/**
 * Writes a whole file or stops the build, so a full disk gives no false success.
 */
function writeFile(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        fail("Cannot write $path.");
    }
}

/**
 * Runs a command and returns its standard output. Its errors go to STDERR.
 *
 * @param list<string> $command
 */
function run(array $command): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);

    if (! is_resource($process)) {
        fail('Cannot run ' . $command[0] . '.');
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);

    if ($exit !== 0) {
        fwrite(STDERR, $output);
        fail(sprintf('%s exited with %d.', implode(' ', array_map(basename(...), array_slice($command, 0, 2))), $exit));
    }

    return $output;
}

$argv ??= [];
$resolution = $argv[3] ?? 'locked';

if (count($argv) < 3 || count($argv) > 4 || ! in_array($resolution, ['locked', 'lowest', 'latest'], true)) {
    fwrite(STDERR, "Usage: php scripts/build-release.php <bookstack-folder> <output-folder> [locked|lowest|latest]\n");
    exit(2);
}

$repository = dirname(__DIR__);
$host = realpath($argv[1]);
$output = $argv[2];

if ($host === false || ! is_file($host . '/version')) {
    fail("No BookStack host at {$argv[1]}.");
}

if ($output === '') {
    fail('The output folder cannot be empty.');
}

if (file_exists($output)) {
    fail("The output folder exists already: $output");
}

$ceiling = futurePath($output);

if (str_contains($ceiling, PATH_SEPARATOR)) {
    fail(sprintf(
        'The real path of the output folder holds "%1$s": %2$s. Git reads GIT_CEILING_DIRECTORIES as a list separated by "%1$s",'
        . ' so the build cannot stop the Git search of Composer at this folder. Use an output folder without "%1$s".',
        PATH_SEPARATOR,
        $ceiling,
    ));
}

if (trim(run(['git', '-C', $repository, 'status', '--porcelain'])) !== '') {
    fail('The Git working tree has changes. Build the release ZIP from a commit.');
}

$sha = trim(run(['git', '-C', $repository, 'rev-parse', 'HEAD']));

if (! mkdir($output, 0755, true)) {
    fail("Cannot create $output.");
}

$output = resolveFolder($output);
$source = $output . '/source';
$build = $output . '/build/bookstack-full-mcp';

if (! mkdir($source)) {
    fail("Cannot create $source.");
}

run(['git', '-C', $repository, 'archive', '--format=tar', '--output=' . $output . '/source.tar', $sha]);
run(['tar', '-xf', $output . '/source.tar', '-C', $source]);

$module = json_decode((string) file_get_contents($source . '/module/bookstack-module.json'), true, flags: JSON_THROW_ON_ERROR);
$version = is_array($module) && is_string($module['version'] ?? null) ? $module['version'] : fail('The module has no version.');
$zipName = sprintf('bookstack-full-mcp-%s.zip', $version);
$zipFile = $output . '/' . $zipName;

putenv('GIT_CEILING_DIRECTORIES=' . $output);
run([PHP_BINARY, $source . '/scripts/build-module.php', $host, $build, $resolution]);
run([PHP_BINARY, $source . '/scripts/zip-folder.php', $build, $zipFile]);

$measure = json_decode(run([
    PHP_BINARY, $source . '/scripts/check-module-zip.php', $zipFile,
    '--forbid', $repository, '--forbid', $host, '--forbid', $output,
]), true, flags: JSON_THROW_ON_ERROR);

run(['rm', '-rf', '--', $output . '/build', $source, $output . '/source.tar']);

if (! is_array($measure) || ($measure['version'] ?? null) !== $version) {
    fail('The check of the ZIP gave another module version.');
}

$sha256 = (string) hash_file('sha256', $zipFile);
$release = [
    'module' => 'bookstack-full-mcp',
    'version' => $version,
    'git_sha' => $sha,
    'bookstack' => trim((string) file_get_contents($host . '/version')),
    'zip' => $zipName,
    'zip_bytes' => filesize($zipFile),
    'zip_sha256' => $sha256,
    'files' => $measure['files'] ?? null,
    'uncompressed_bytes' => $measure['uncompressed_bytes'] ?? null,
    'limit_bytes' => $measure['limit_bytes'] ?? null,
];
$json = json_encode($release, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

writeFile($output . '/SHA256SUMS', $sha256 . '  ' . $zipName . "\n");
writeFile($output . '/release.json', $json);
echo $json;
