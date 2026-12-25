<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

use BookStack\Entities\Models\Page;

/**
 * The pages that the Page double of tests/Doubles/bookstack-models.php finds by ID.
 */
final class PageStore
{
    /** The web URL of each stored page. */
    public const string URL = 'https://wiki.example/books/guide/page/intro';

    /**
     * @var array<int, Page>
     */
    public static array $pages = [];

    public function find(mixed $id): ?Page
    {
        return is_int($id) ? self::$pages[$id] ?? null : null;
    }
}
