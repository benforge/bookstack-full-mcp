<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataBody;

it('keeps a body of exactly the limit, received in chunks', function (): void {
    $body = new MetadataBody(5120);

    $written = $body->write(str_repeat('a', 4096)) + $body->write(str_repeat('b', 1024));

    expect($written)->toBe(5120)
        ->and((string) $body)->toBe(str_repeat('a', 4096) . str_repeat('b', 1024));
});

it('throws at the first byte over the limit and keeps nothing of the chunk', function (): void {
    $body = new MetadataBody(5120);
    $body->write(str_repeat('a', 5120));

    expect(fn (): int => $body->write('b'))->toThrow(InvalidClientMetadata::class, 'larger than 5120 bytes')
        ->and($body->getSize())->toBe(5120);
});

it('throws on a first chunk larger than the limit', function (): void {
    $body = new MetadataBody(5120);

    expect(fn (): int => $body->write(str_repeat('a', 16384)))->toThrow(InvalidClientMetadata::class)
        ->and($body->getSize())->toBe(0);
});
