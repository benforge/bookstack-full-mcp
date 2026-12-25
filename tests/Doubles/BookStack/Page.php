<?php

declare(strict_types=1);

namespace BookStack\Entities\Models;

use BookStackFullMcp\Tests\Doubles\PageStore;

final class Page
{
    public bool $draft = false;

    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        $this->draft = ($attributes['draft'] ?? false) === true;
    }

    public static function query(): PageStore
    {
        return new PageStore();
    }

    public function getUrl(string $path = ''): string
    {
        return PageStore::URL . $path;
    }
}
