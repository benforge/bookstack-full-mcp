<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\PageSource;
use BookStackFullMcp\Tools\PageAction;

it('refuses a page that is not published or has no revision number', function (array|string $page): void {
    expect(fn (): PageSource => PageSource::from(new GatewayResult(200, $page)))
        ->toThrow(DomainException::class, 'Select a published page.');
})->with([
    'a draft' => [['draft' => true, 'revision_count' => 0, 'raw_html' => '', 'markdown' => '']],
    'no draft flag' => [['revision_count' => 1, 'raw_html' => '', 'markdown' => '']],
    'no revision number' => [['draft' => false, 'raw_html' => '', 'markdown' => '']],
    'a body that is not JSON' => ['<html></html>'],
]);

it('refuses a page without its HTML and Markdown source', function (array $source): void {
    expect(fn (): PageSource => PageSource::from(new GatewayResult(200, ['draft' => false, 'revision_count' => 1] + $source)))
        ->toThrow(DomainException::class, 'The page source is unavailable.');
})->with([
    'no HTML' => [['markdown' => '']],
    'no Markdown' => [['raw_html' => '<p>One</p>']],
    'a null Markdown source' => [['raw_html' => '<p>One</p>', 'markdown' => null]],
]);

it('refuses an edit without new text', function (string $content): void {
    $source = PageSource::from(new GatewayResult(200, [
        'draft' => false, 'revision_count' => 1, 'editor' => 'markdown', 'raw_html' => '<p>One</p>', 'markdown' => 'One',
    ]));

    expect(fn (): array => $source->edit(PageAction::Append, $content, '', ''))
        ->toThrow(DomainException::class, 'Give the new text.');
})->with(['', " \n\t"]);

it('refuses a read action as a page edit', function (PageAction $action, string $markdown): void {
    $source = PageSource::from(new GatewayResult(200, [
        'draft' => false, 'revision_count' => 1, 'raw_html' => '<p>One</p>', 'markdown' => $markdown,
    ]));

    expect(fn (): array => $source->edit($action, 'Two', '', ''))
        ->toThrow(DomainException::class, 'Select a page edit.');
})->with([PageAction::Outline, PageAction::ReadSection])->with(['Markdown' => 'One', 'HTML' => '']);
