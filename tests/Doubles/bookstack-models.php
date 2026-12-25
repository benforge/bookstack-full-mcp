<?php

declare(strict_types=1);

/*
 * In-memory doubles of the BookStack models that a tool reads. The host
 * provides the real classes, and stubs/bookstack.php gives their signatures
 * to PHPStan. A unit test loads this file to run a tool without BookStack.
 */

namespace BookStack\Users\Models {
    final class User {}
}

namespace BookStack\Entities\Models {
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
}
