<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Probes;

use BookStack\Uploads\ImageResizer;

// The check discards the resized bytes. Record the settings and run the native decoder.
final class CoverResizer extends ImageResizer
{
    /** @var list<array{?int, ?int, bool}> */
    public array $settings = [];

    public function resizeImageData(string $imageData, ?int $width, ?int $height, bool $keepRatio, ?string $format = null): string
    {
        $this->settings[] = [$width, $height, $keepRatio];

        return parent::resizeImageData($imageData, $width, $height, $keepRatio, $format);
    }
}
