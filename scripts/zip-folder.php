<?php

declare(strict_types=1);

/*
 * Packs a folder into a ZIP file, with the folder as the top-level entry, as
 * the BookStack module installer accepts it. The entries are in path order.
 *
 * Usage: php scripts/zip-folder.php <folder> <zip-file>
 */

$argv ??= [];
if (count($argv) !== 3) {
    fwrite(STDERR, "Usage: php scripts/zip-folder.php <folder> <zip-file>\n");
    exit(2);
}

[, $folder, $output] = $argv;

$folder = rtrim($folder, '/');
$name = basename($folder);
$paths = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file instanceof SplFileInfo && $file->isFile()) {
        $paths[] = substr($file->getPathname(), strlen($folder) + 1);
    }
}

sort($paths, SORT_STRING);

$zip = new ZipArchive();

if ($zip->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot create $output\n");
    exit(1);
}

foreach ($paths as $path) {
    $zip->addFile($folder . '/' . $path, $name . '/' . $path);
}

if (! $zip->close()) {
    fwrite(STDERR, "Cannot write $output\n");
    exit(1);
}

echo sprintf('Packed %s into %s.', $name, basename($output)), PHP_EOL;
