<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\PageText;

it('requires a single exact match including overlapping occurrences', function (string $find): void {
    expect(fn (): string => PageText::replace('café aaa', $find, 'new'))->toThrow(DomainException::class);
})->with(['', 'absent', 'aa', 'Café']);

it('changes only the matching bytes in a Markdown page', function (): void {
    expect(PageText::replace("café\r\nold  \r\n{{@4}}", 'old', 'new'))->toBe("café\r\nnew  \r\n{{@4}}");
});

it('refuses changes to page includes', function (): void {
    expect(fn () => PageText::checkIncludes('a {{@42#bkmrk-a}}', 'a {{@43#bkmrk-a}}'))->toThrow(DomainException::class);
});
