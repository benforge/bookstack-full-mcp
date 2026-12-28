<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ClientMetadataDocument;

it('says that a revocation warning records at most the log length of the client ID', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/install.md');
    expect($guide)->toContain('## Revoke authorizations');
    $section = explode("\n## ", explode('## Revoke authorizations', $guide)[1])[0];
    $length = number_format(ClientMetadataDocument::logLength());

    expect($section)->toMatch('/compares the exact value of `--client`/i')
        ->toMatch('/records? at most the first ' . $length . ' characters of the client ID\./i')
        ->toMatch('/URL, they record at most the first ' . $length . ' characters of its origin and path\./i')
        ->toMatch('/records two types of warning/i')
        ->toMatch('/omit tokens and their fingerprints/i');
    expect($section)->not->toMatch('/full ID/i');
});
