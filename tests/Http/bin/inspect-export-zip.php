<?php

declare(strict_types=1);

require_once __DIR__ . '/host.php';

/** Opens a page export with the ZIP extension of the BookStack host. */
$zip = new ZipArchive();
if ($zip->open(httpFixtureArgument(1), ZipArchive::CHECKCONS) !== true) {
    throw new RuntimeException('Cannot open the page export ZIP.');
}

try {
    $data = $zip->getFromName('data.json');

    if ($zip->numFiles !== 2 || $data === false || $zip->locateName('files/') === false) {
        throw new RuntimeException('Unexpected entries in the page export ZIP.');
    }

    echo $data;
} finally {
    $zip->close();
}
