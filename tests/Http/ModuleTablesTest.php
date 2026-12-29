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

/**
 * The definition and the rows of each saved copy of a module table, in the order of the tables.
 *
 * @return list<string>
 */
function httpSavedModuleTablesState(): array
{
    $state = [];

    foreach (Database::savedModuleTables() as $table) {
        $state[] = Database::definition($table) . Database::dump($table);
    }

    return $state;
}

/**
 * The saved copies of an earlier call, or of the mutation run, are the tables
 * of the first install. Start from them, so that a check saves them again and
 * does not replace them with the state of an earlier check.
 */
function httpStartFromSavedModuleTables(): void
{
    if (Database::hasSavedModuleTables()) {
        Database::restoreModuleTables();
    }
}

function httpExpectSavedModuleTablesRoundTrip(): void
{
    httpStartFromSavedModuleTables();

    $saved = httpModuleTablesState();
    Database::saveModuleTables();

    expect($saved)->toHaveCount(4);

    OAuth::issue('reader', OAuth::READ);
    Script::run('legacy-refresh-schema.php', [Fixtures::get()->instancePath()]);

    expect(httpModuleTablesState())->not->toBe($saved);

    Database::restoreModuleTables();

    expect(httpModuleTablesState())->toBe($saved);
}

// A mutant can stop a test half way and leave the module tables broken. The
// mutation runner puts back the saved tables before the next mutant runs.
it('puts back the saved module tables with their definitions and rows', function (): void {
    httpExpectSavedModuleTablesRoundTrip();
});

// The saved tables are those of the first install, which the setup of the
// instance made. The mutants and the control runs that follow in the same
// instance start from them. This check must not replace them with the tables
// that the update path made, which the checks before it in the run can leave.
// It does not drop the tables: the tokens of the run live in their rows.
it('keeps the saved module tables of the first install when the tables come from the update path', function (): void {
    httpStartFromSavedModuleTables();
    Database::saveModuleTables();
    $first = httpSavedModuleTablesState();
    $before = httpModuleTablesState();
    Script::run('legacy-refresh-schema.php', [Fixtures::get()->instancePath()]);
    Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    expect(httpModuleTablesState())->not->toBe($before);

    httpExpectSavedModuleTablesRoundTrip();

    expect(httpSavedModuleTablesState())->toBe($first)
        ->and(httpModuleTablesState())->toBe($before);
});
