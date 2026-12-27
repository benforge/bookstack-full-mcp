<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;

/**
 * The definition and the rows of each module table.
 *
 * @return array<string, array{string, string}>
 */
function httpModuleTablesState(): array
{
    $state = [];

    foreach (Database::moduleTables() as $table) {
        $state[$table] = [Database::definition($table), Database::dump($table)];
    }

    return $state;
}

// A mutant can stop a test half way and leave the module tables broken. The
// mutation runner puts back the saved tables before the next mutant runs.
it('puts back the saved module tables with their definitions and rows', function (): void {
    $saved = httpModuleTablesState();
    Database::saveModuleTables();

    expect($saved)->toHaveCount(4);

    OAuth::issue('reader', OAuth::READ);
    Script::run('legacy-refresh-schema.php', [Fixtures::get()->instancePath()]);

    expect(httpModuleTablesState())->not->toBe($saved);

    Database::restoreModuleTables();

    expect(httpModuleTablesState())->toBe($saved);
});
