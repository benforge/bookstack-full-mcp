<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

final readonly class Export
{
    public function __construct(public ExportFamily $family, public ExportFormat $format)
    {
    }

    public function operation(): Operation
    {
        $path = $this->family->path();

        return new Operation('bookstack_' . $path . '_export_' . $this->format->value, 'GET', $path . '/{id}/export/' . $this->format->value, $this);
    }
}
