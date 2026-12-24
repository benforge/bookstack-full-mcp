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

    /**
     * A file format: the client gets a link to the native web export, not the bytes.
     */
    public function isFile(): bool
    {
        return $this === self::Pdf || $this === self::Zip;
    }
}
