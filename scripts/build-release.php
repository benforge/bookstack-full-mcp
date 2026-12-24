<?php

declare(strict_types=1);

/*
 * Builds the release ZIP of the module for one BookStack host, with its
 * evidence.
 *
 * 1. Refuses a Git working tree with changes, so the ZIP comes from one commit.
 * 2. Builds the module folder with build-module.php and packs it with
 *    zip-folder.php.
 * 3. Checks the ZIP with check-module-zip.php: the size limit of the BookStack
 *    installer, the module metadata, and no path of the build (repository,
 *    host and output folders).
 * 4. Writes these files to the output folder, and release.json to the
 *    standard output:
 *    - bookstack-full-mcp-<version>-<Git SHA>.zip, the release ZIP;
 *    - SHA256SUMS, for "sha256sum -c SHA256SUMS";
 *    - release.json: module version, Git SHA, BookStack version, ZIP name,
 *      bytes and SHA-256, uncompressed bytes and limit.
 *
 * Usage: php scripts/build-release.php <bookstack-folder> <output-folder>
 */

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * Runs a command and returns its standard output. Its errors go to STDERR.
 *
 * @param list<string> $command
 */
function run(array $command): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);

    if (!is_resource($process)) {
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

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/build-release.php <bookstack-folder> <output-folder>\n");
    exit(2);
}

$repository = dirname(__DIR__);
$host = realpath($argv[1]);
$output = $argv[2];

if ($host === false || !is_file($host . '/version')) {
    fail("No BookStack host at {$argv[1]}.");
}

if (file_exists($output)) {
    fail("The output folder exists already: $output");
}

if (trim(run(['git', '-C', $repository, 'status', '--porcelain'])) !== '') {
    fail('The Git working tree has changes. Build the release ZIP from a commit.');
}

$sha = trim(run(['git', '-C', $repository, 'rev-parse', 'HEAD']));
$module = json_decode((string) file_get_contents($repository . '/module/bookstack-module.json'), true, flags: JSON_THROW_ON_ERROR);
$version = is_array($module) && is_string($module['version'] ?? null) ? $module['version'] : fail('The module has no version.');

mkdir($output, 0755, true);
$output = (string) realpath($output);
$build = $output . '/build/bookstack-full-mcp';
$zipName = sprintf('bookstack-full-mcp-%s-%s.zip', $version, $sha);
$zipFile = $output . '/' . $zipName;

run([PHP_BINARY, $repository . '/scripts/build-module.php', $host, $build]);
run([PHP_BINARY, $repository . '/scripts/zip-folder.php', $build, $zipFile]);
run(['rm', '-rf', '--', $output . '/build']);

$measure = json_decode(run([
    PHP_BINARY, $repository . '/scripts/check-module-zip.php', $zipFile,
    '--forbid', $repository, '--forbid', $host, '--forbid', $output,
]), true, flags: JSON_THROW_ON_ERROR);

if (!is_array($measure) || ($measure['version'] ?? null) !== $version) {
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

file_put_contents($output . '/SHA256SUMS', $sha256 . '  ' . $zipName . "\n");
file_put_contents($output . '/release.json', $json);
echo $json;
