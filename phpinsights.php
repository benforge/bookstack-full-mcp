<?php

declare(strict_types=1);

use SlevomatCodingStandard\Sniffs\Functions\StaticClosureSniff;

return [
    'remove' => [
        // The project sets no line length limit. PHP Insights reports each line longer than 80 characters.
        'PHP_CodeSniffer\Standards\Generic\Sniffs\Files\LineLengthSniff',
        // Pest binds each test closure to its test case, and PHP cannot bind a static closure.
        StaticClosureSniff::class,
    ],
    'requirements' => [
        'min-quality' => 82,
        'min-complexity' => 83,
        'min-architecture' => 94,
        'min-style' => 90,
    ],
];
