<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\Mcp\ToolFamilies;
use BookStackFullMcp\Module\Settings;

function toolFamiliesGuideSection(): string
{
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/install.md');
    expect($guide)->toContain('## Turn off tool families');

    return explode("\n## ", explode('## Turn off tool families', $guide)[1])[0];
}

it('lists in the install guide the tool family names of the catalog, and no other', function (): void {
    preg_match_all('/^\| `([^`]+)` \|/m', toolFamiliesGuideSection(), $matches);
    $names = $matches[1];
    sort($names);

    expect($names)->toBe(ToolFamilies::names());
});

it('gives in the install guide an example that the settings accept', function (): void {
    preg_match('/```json\n(.+?)\n```/s', toolFamiliesGuideSection(), $example);
    $settings = json_decode($example[1] ?? '', true, flags: JSON_THROW_ON_ERROR);

    expect(is_array($settings) ? Settings::fromArray($settings)->disabledToolFamilies : null)->toBe(['users', 'write']);
});

it('tells in the install guide which family holds each tool without a REST route', function (): void {
    expect(toolFamiliesGuideSection())
        ->toMatch('/^\| `content-permissions` \|[^\n]*roles and accounts[^\n]*$/m')
        ->toMatch('/^\| `my-account` \|[^\n]*name and ID of the signed-in account[^\n]*$/m')
        ->toMatch('/^\| `write` \|[^\n]*roles and accounts[^\n]*$/m');
});

/** The catalog entry of a tool, for the family checks of the guide. */
function toolFamiliesGuideEntry(string $tool): CatalogEntry
{
    $entry = Catalog::find($tool);
    expect($entry)->not->toBeNull($tool);

    return $entry ?? throw new LogicException($tool);
}

it('tells in the install guide what the example turns off, and that the read of the signed-in account stays on', function (): void {
    $example = explode('```json', toolFamiliesGuideSection())[0];

    expect($example)->toContain('This example turns off the tools for accounts, every tool that creates, changes, or deletes content, and the tool that lists the roles and accounts to choose for content permissions.')
        ->and($example)->toContain('The tool that reads the name and ID of the signed-in account stays on.')
        ->and(ToolFamilies::disables(toolFamiliesGuideEntry('bookstack_content_permissions_choices_list'), ['users', 'write']))->toBeTrue()
        ->and(ToolFamilies::disables(toolFamiliesGuideEntry('bookstack_my_account_read'), ['users', 'write']))->toBeFalse();
});

it('tells in the install guide that the roles, users and admin families keep the two account reads on', function (string $family): void {
    $keeps = 'It does not turn off the tool that lists the roles and accounts to choose for content permissions (`content-permissions`), or the tool that reads the name and ID of the signed-in account (`my-account`).';

    expect(toolFamiliesGuideSection())->toMatch('/^\| `' . $family . '` \| [^\n]*' . preg_quote($keeps, '/') . ' \|$/m')
        ->and(ToolFamilies::disables(toolFamiliesGuideEntry('bookstack_content_permissions_choices_list'), [$family]))->toBeFalse()
        ->and(ToolFamilies::disables(toolFamiliesGuideEntry('bookstack_my_account_read'), [$family]))->toBeFalse();
})->with(['roles', 'users', 'admin']);
