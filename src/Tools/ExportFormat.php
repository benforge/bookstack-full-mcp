<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

/** A native BookStack page export format. */
enum ExportFormat: string
{
    case Html = 'html';
    case Markdown = 'markdown';
    case Pdf = 'pdf';
    case PlainText = 'plaintext';
    case Zip = 'zip';

    public function binaryMimeType(): ?string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Zip => 'application/zip',
            default => null,
        };
    }
}
