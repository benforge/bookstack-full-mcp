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
        'min-quality' => 82.8,
        'min-complexity' => 88.5,
        'min-architecture' => 94.1,
        'min-style' => 98.7,
    ],
];
