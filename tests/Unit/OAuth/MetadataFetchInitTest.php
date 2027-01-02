<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Deadline;
use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataFetch;
use BookStackFullMcp\OAuth\MetadataTransfer;

it('refuses the document when curl cannot create a handle', function (): void {
    // curl_init() returns false on failure. Pass that result to the same check as a real request.
    $configure = new ReflectionMethod(MetadataFetch::class, 'configure');

    expect(fn (): mixed => $configure->invoke(null, false, 'https://client.example.test/client.json', new MetadataTransfer(5120), Deadline::in(5000)))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the metadata document cannot be fetched.');
});
