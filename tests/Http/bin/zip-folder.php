<?php

declare(strict_types=1);

/*
 * Packs a folder into a ZIP file, with the folder as the top-level entry, as
 * the BookStack module installer accepts it.
 *
 * Usage: php zip-folder.php <folder> <zip-file>
 */

[, $folder, $output] = $argv;

$folder = rtrim($folder, '/');
$name = basename($folder);
$zip = new ZipArchive();

if ($zip->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot create $output\n");
    exit(1);
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    if ($file->isFile()) {
        $zip->addFile($file->getPathname(), $name . '/' . substr($file->getPathname(), strlen($folder) + 1));
    }
}

$zip->close();
echo sprintf('Packed %s into %s.', $name, basename($output)), PHP_EOL;
