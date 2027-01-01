<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\DemoCompany;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;

/*
 * The data of the demonstration films: scripts/demo/seed.php on an empty
 * instance with the module, then again after the data changed.
 */

/**
 * Tables of the schema outside the prefix of the demonstration data, as the
 * tables of the demonstration bench or of another bench in the same schema.
 *
 * @return list<string>
 */
function demoWitnessTables(): array
{
    return ['bsfm_dem2_witness', 'bsfm_demo_witness'];
}

/** @return list<string> The tables of the test schema whose name starts with the text. */
function demoSchemaTables(string $start): array
{
    $statement = Database::pdo()->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE ? ORDER BY table_name');
    $statement->execute([Fixtures::get()->database()['name'], str_replace('_', '\\_', $start) . '%']);

    return array_values(array_filter($statement->fetchAll(PDO::FETCH_COLUMN), is_string(...)));
}

/** @return list<string> The witness tables that the schema still has. */
function demoWitnessesLeft(): array
{
    return array_values(array_filter(demoWitnessTables(), fn (string $table): bool => demoSchemaTables($table) === [$table]));
}

beforeAll(function (): void {
    foreach (demoWitnessTables() as $table) {
        Database::pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $table . '` (id INT)');
    }
});

afterAll(function (): void {
    DemoCompany::remove();
    foreach (demoWitnessTables() as $table) {
        Database::pdo()->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
});

/** @return array<string, int> The ID of each account, by e-mail address. */
function companyAccounts(DemoCompany $company): array
{
    $accounts = [];
    foreach ($company->rows('users') as $user) {
        if (Json::get($user, 'system_name') === null) {
            $accounts[Json::string($user, 'email')] = Json::int($user, 'id');
        }
    }

    return $accounts;
}

/** @return list<string> The role names of one account. */
function companyRolesOf(DemoCompany $company, int $user): array
{
    $roles = [];
    foreach ($company->column('role_user', 'role_id', ['user_id' => $user]) as $role) {
        $roles = [...$roles, ...$company->column('roles', 'display_name', ['id' => $role])];
    }

    return array_values(array_filter($roles, is_string(...)));
}

/** @return list<string> "Name=Value" for each tag of one page. */
function companyTagsOf(DemoCompany $company, int $page): array
{
    $tags = [];
    foreach ($company->rows('tags') as $tag) {
        if (Json::int($tag, 'entity_id') === $page && Json::string($tag, 'entity_type') === 'page') {
            $tags[] = Json::string($tag, 'name') . '=' . Json::string($tag, 'value');
        }
    }

    return $tags;
}

/** @return list<string> The names of the pages with the tag Status=Draft, by last update before or after the date. */
function companyDrafts(DemoCompany $company, string $comparison, string $date): array
{
    $names = [];
    foreach ($company->entities('page') as $name => $page) {
        $updated = Json::string($page, 'updated_at');
        $match = $comparison === 'before' ? $updated < $date : $updated > $date;
        if ($match && in_array('Status=Draft', companyTagsOf($company, Json::int($page, 'id')), true)) {
            $names[] = $name;
        }
    }

    return $names;
}

it('creates four accounts under example.com, each with its role', function (): void {
    $company = DemoCompany::get();
    $accounts = companyAccounts($company);

    expect(array_keys($accounts))->toBe([
        'morgan.lee@example.com', 'alex.carter@example.com', 'jordan.blake@example.com', 'sam.rivera@example.com',
    ]);
    expect(array_map(fn (int $id): array => companyRolesOf($company, $id), $accounts))->toBe([
        'morgan.lee@example.com' => ['Admin'],
        'alex.carter@example.com' => ['Editor'],
        'jordan.blake@example.com' => ['HR'],
        'sam.rivera@example.com' => ['Support'],
    ]);
    foreach ($company->column('users', 'email') as $email) {
        expect($email)->toBeString()->toEndWith('@example.com');
    }
});

it('creates a Support role and an HR role that can use the module', function (): void {
    $company = DemoCompany::get();
    $names = $company->column('roles', 'display_name');
    $roles = array_combine(array_filter($names, is_string(...)), $company->column('roles', 'id'));

    expect($names)->toBe(['Admin', 'Editor', 'Viewer', 'Public', 'HR', 'Support']);
    foreach (['HR', 'Support'] as $role) {
        $id = $roles[$role] ?? null;
        expect($company->column('role_permissions', 'name', ['role_id' => $id]))
            ->toContain('access-api', 'page-view-all', 'page-update-all');
    }
});

it('creates 3 shelves, 8 books and 40 pages with absolute dates', function (): void {
    $company = DemoCompany::get();

    expect(array_keys($company->entities('bookshelf')))->toBe(['Operations', 'Service desk', 'Company'])
        ->and($company->entities('book'))->toHaveCount(8)
        ->and($company->entities('page'))->toHaveCount(40)
        ->and($company->column('entities', 'deleted_at'))->each->toBeNull()
        ->and($company->column('entities', 'draft', ['type' => 'page']))->each->toBe(0);

    $operations = Json::int($company->entities('bookshelf')['Operations'], 'id');
    $books = $company->column('shelf_books', 'book_id', ['bookshelf_id' => $operations]);
    expect(array_map(fn (mixed $id): mixed => $company->column('entities', 'name', ['id' => $id, 'type' => 'book'])[0], $books))
        ->toBe(['Operations', 'Backups and recovery', 'Monitoring']);
    expect(Json::string($company->entities('book')['Operations'], 'created_at'))->toBe('2025-09-02 09:30:00');
});

it('tags drafts that nobody updated since June 2026 and drafts updated later', function (): void {
    $company = DemoCompany::get();

    expect(companyDrafts($company, 'before', '2026-06-01'))->toBe([
        'Network switch restart', 'Old firewall rules', 'Dashboard guide', 'Slow file share', 'Remote work',
        'Cloud migration plan',
    ]);
    expect(companyDrafts($company, 'after', '2026-07-01'))->toBe([
        'Patch day notes', 'Remote support sessions', 'Laptop refresh',
    ]);
});

it('keeps the dated revisions of the backup retention on the Restore procedure page', function (): void {
    $company = DemoCompany::get();
    $accounts = array_flip(companyAccounts($company));
    $page = $company->entities('page')['Restore procedure'];
    $where = ['page_id' => Json::int($page, 'id')];

    expect($company->column('revisions', 'created_at', $where))
        ->toBe(['2026-03-09 10:15:00', '2026-08-21 15:40:00', '2026-11-17 14:32:00'])
        ->and(array_map(fn (mixed $id): ?string => is_int($id) ? $accounts[$id] ?? null : null, $company->column('revisions', 'created_by', $where)))
        ->toBe(['alex.carter@example.com', 'morgan.lee@example.com', 'sam.rivera@example.com'])
        ->and(Json::string($page, 'updated_at'))->toBe('2026-11-17 14:32:00');

    $texts = $company->column('revisions', 'text', $where);
    expect($texts[1])->toBeString()->toContain('for 30 days')
        ->and($texts[2])->toBeString()->toContain('for 7 days');
    expect($texts[2])->not->toContain('for 30 days');
    expect($company->column('activities', 'created_at', ['type' => 'page_update', 'loggable_id' => $where['page_id']]))
        ->toBe(['2026-08-21 15:40:00', '2026-11-17 14:32:00']);
});

it('shows the salary page to the HR account and to the administrator only', function (): void {
    $company = DemoCompany::get();

    expect(Json::array($company->first, 'visible_pages.Salaries 2027'))
        ->toBe(['morgan.lee@example.com', 'jordan.blake@example.com'])
        ->and(Json::array($company->first, 'visible_pages.Restore procedure'))
        ->toBe(['morgan.lee@example.com', 'alex.carter@example.com', 'jordan.blake@example.com', 'sam.rivera@example.com']);
});

it('keeps the account passwords in a private file', function (): void {
    DemoCompany::get();

    expect(fileperms(DemoCompany::accountsFile()) & 0777)->toBe(0600)
        ->and(array_keys(Json::array(['a' => json_decode((string) file_get_contents(DemoCompany::accountsFile()), true)], 'a')))
        ->toBe(['morgan.lee@example.com', 'alex.carter@example.com', 'jordan.blake@example.com', 'sam.rivera@example.com']);
});

it('gives the same state when it runs again after the films changed the data', function (): void {
    $company = DemoCompany::get();

    expect($company->second)->toBe($company->first);
});

it('creates and drops only the tables of a prefix of its own', function (): void {
    DemoCompany::get();
    expect(demoWitnessesLeft())->toBe(demoWitnessTables());

    $prefix = DemoCompany::prefix();
    expect($prefix)->toMatch('/^bsfm_[0-9a-f]{4}_$/');
    expect($prefix)->not->toBe(Fixtures::get()->database()['prefix']);
    expect(demoSchemaTables($prefix))->toContain($prefix . 'users');
    DemoCompany::remove();
    expect(demoSchemaTables($prefix))->toBe([])
        ->and(demoWitnessesLeft())->toBe(demoWitnessTables());
});
