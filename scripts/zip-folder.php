<?php

declare(strict_types=1);

/*
 * Packs a folder into a ZIP file, with the folder as the top-level entry, as
 * the BookStack module installer accepts it. The entries are in path order.
 *
 * The ZIP holds only the paths and the contents of the files, so that two
 * builds of the same files give the same ZIP. Each entry has the same fixed
 * time, 1980-01-01 00:00:00 UTC, the first time of the ZIP format. Each entry
 * has the mode 0644, or 0755 if the owner can execute the file.
 *
 * Usage: php scripts/zip-folder.php <folder> <zip-file>
 */

$argv ??= [];
if (count($argv) !== 3) {
    fwrite(STDERR, "Usage: php scripts/zip-folder.php <folder> <zip-file>\n");
    exit(2);
}

[, $folder, $output] = $argv;

// The ZIP format keeps the local time. The time of the entries thus must not
// depend on the time zone of the build.
putenv('TZ=UTC');
const ENTRY_TIME = 315532800;

$folder = rtrim($folder, '/');
$name = basename($folder);
$paths = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file instanceof SplFileInfo && $file->isFile()) {
        $paths[substr($file->getPathname(), strlen($folder) + 1)] = $file->getPerms();
    }
}

ksort($paths, SORT_STRING);

$zip = new ZipArchive();

if ($zip->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot create $output\n");
    exit(1);
}

foreach ($paths as $path => $permissions) {
    $entry = $name . '/' . $path;
    $mode = ($permissions & 0100) === 0 ? 0100644 : 0100755;
    if (! $zip->addFile($folder . '/' . $path, $entry)
        || ! $zip->setMtimeName($entry, ENTRY_TIME)
        || ! $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, $mode << 16)) {
        fwrite(STDERR, "Cannot add $entry to $output\n");
        exit(1);
    }
}

if (! $zip->close()) {
    fwrite(STDERR, "Cannot write $output\n");
    exit(1);
}

echo sprintf('Packed %s into %s.', $name, basename($output)), PHP_EOL;
