<?php

declare(strict_types=1);

/*
 * Creates the data of the demonstration films in a BookStack instance: the
 * fictitious IT company of scripts/demo/company.json, with its accounts,
 * roles, shelves, books, chapters, pages, tags, revisions and audit log.
 * Each date comes from the data file: the dates do not change between runs.
 *
 * The script first removes all the content, the recycle bin, the audit log,
 * and each account and role that the data file does not list. Then it
 * creates the content again, in the same order. Two runs give the same state,
 * with the same IDs. An account of the data file keeps its ID and its OAuth
 * connections.
 *
 * Usage: php scripts/demo/seed.php <instance> <accounts-file>
 *
 * <accounts-file> is a private file (mode 0600) with the password of each
 * account. The script creates it when it is missing, and keeps the passwords
 * of an existing file. It never prints a password.
 */

use BookStack\Entities\Models\Book;
use BookStack\Entities\Models\Entity;
use BookStack\Entities\Models\Page;
use BookStack\Entities\Repos\BookRepo;
use BookStack\Entities\Repos\BookshelfRepo;
use BookStack\Entities\Repos\ChapterRepo;
use BookStack\Entities\Repos\PageRepo;
use BookStack\Entities\Tools\Markdown\MarkdownToHtml;
use BookStack\Permissions\PermissionsRepo;
use BookStack\Users\Models\Role;
use BookStack\Users\Models\User;
use BookStack\Users\UserRepo;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** The BookStack tables of the content and of its history. The script empties them. */
const DEMO_CONTENT_TABLES = [
    'activities', 'attachments', 'bookshelves_books', 'comments', 'deletions', 'entities',
    'entity_container_data', 'entity_page_data', 'entity_permissions', 'favourites', 'images',
    'joint_permissions', 'mention_history', 'page_revisions', 'page_update_drafts', 'references',
    'search_terms', 'slug_history', 'tags', 'views', 'watches',
];

function demoBoot(string $instance): Application
{
    require_once $instance . '/vendor/autoload.php';
    $app = require $instance . '/bootstrap/app.php';
    if (! $app instanceof Application) {
        throw new RuntimeException('BookStack did not return a Laravel application.');
    }
    $app->make(ConsoleKernel::class)->bootstrap();
    // No avatar download and no other external service for the fictitious accounts.
    config(['services.disable_services' => true, 'services.avatar_url' => false]);

    return $app;
}

/** @return array<array-key, mixed> */
function demoJson(string $file): array
{
    $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

    return is_array($data) ? $data : throw new RuntimeException("{$file} is not a JSON object.");
}

/**
 * @param array<array-key, mixed> $item
 *
 * @return list<array<array-key, mixed>>
 */
function demoList(array $item, string $key): array
{
    return array_values(array_filter(Arr::array($item, $key, []), is_array(...)));
}

/**
 * Keeps the rows without a system name. BookStack gives an empty system name
 * to the roles that it creates, and no system name to the other rows.
 *
 * @template T of \Illuminate\Database\Eloquent\Model
 *
 * @param \Illuminate\Database\Eloquent\Builder<T> $query
 *
 * @return \Illuminate\Database\Eloquent\Builder<T>
 */
function demoWithoutSystemName(Illuminate\Database\Eloquent\Builder $query): Illuminate\Database\Eloquent\Builder
{
    return $query->where(static function (Illuminate\Database\Eloquent\Builder $names): void {
        $names->where('system_name', '=', null)->orWhere('system_name', '=', '');
    });
}

/** Acts as the account at the date of the data for each change that follows. */
function demoActAs(User $user, string $date): void
{
    Auth::setUser($user);
    Carbon::setTestNow(Carbon::parse($date));
}

/**
 * Creates or updates the roles of the data file.
 *
 * @param list<array<array-key, mixed>> $roles
 *
 * @return array<string, int> The ID of each role, by name, with the Admin role.
 */
function demoRoles(Application $app, array $roles): array
{
    $repository = $app->make(PermissionsRepo::class);
    $ids = ['Admin' => Role::query()->where('system_name', '=', 'admin')->firstOrFail()->id];
    foreach ($roles as $role) {
        Carbon::setTestNow(Carbon::parse(Arr::string($role, 'created')));
        $name = Arr::string($role, 'name');
        $input = ['display_name' => $name, 'description' => Arr::string($role, 'description'),
            'permissions' => Arr::array($role, 'permissions'),
        ];
        $existing = demoWithoutSystemName(Role::query())->where('display_name', '=', $name)->first();
        $ids[$name] = $existing instanceof Role
            ? $repository->updateRole($existing->id, $input)->id
            : $repository->saveNewRole($input)->id;
    }

    return $ids;
}

/**
 * Reads the passwords of the accounts file, and adds one for each new account.
 *
 * @param list<array<array-key, mixed>> $accounts
 *
 * @return array<string, string> The password of each account, by e-mail address.
 */
function demoPasswords(array $accounts, string $file): array
{
    $passwords = is_file($file) ? demoJson($file) : [];
    $result = [];
    foreach ($accounts as $account) {
        $email = Arr::string($account, 'email');
        $result[$email] = Arr::string($passwords, $email, Str::password(24, symbols: false));
    }
    $umask = umask(0077);
    file_put_contents($file, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
    umask($umask);
    chmod($file, 0600);

    return $result;
}

/**
 * Creates or updates the accounts of the data file.
 *
 * @param list<array<array-key, mixed>> $accounts
 * @param array<string, int> $roles
 * @param array<string, string> $passwords
 *
 * @return array<string, User> Each account, by e-mail address.
 */
function demoAccounts(Application $app, array $accounts, array $roles, array $passwords): array
{
    $repository = $app->make(UserRepo::class);
    $users = [];
    foreach ($accounts as $account) {
        Carbon::setTestNow(Carbon::parse(Arr::string($account, 'created')));
        $email = Arr::string($account, 'email');
        $input = ['name' => Arr::string($account, 'name'), 'email' => $email,
            'roles' => [$roles[Arr::string($account, 'role')]],
        ];
        $user = User::query()->where('email', '=', $email)->first();
        if (! $user instanceof User) {
            $user = $repository->createWithoutActivity([...$input, 'password' => $passwords[$email]], true);
        } elseif (! Hash::check($passwords[$email], Arr::string($user->getAttributes(), 'password'))) {
            $user = $repository->updateWithoutActivity($user, [...$input, 'password' => $passwords[$email]], true);
        } else {
            $user = $repository->updateWithoutActivity($user, $input, true);
        }
        // A fresh copy: the permission checks then read the roles of this run.
        $users[$email] = $user->refresh();
    }

    return $users;
}

/**
 * Removes the accounts and the roles that the data file does not list.
 *
 * @param array<string, User> $accounts
 * @param array<string, int> $roles
 */
function demoRemoveOthers(Application $app, array $accounts, array $roles): void
{
    $owner = reset($accounts);
    if (! $owner instanceof User) {
        throw new RuntimeException('The data file has no account.');
    }
    Auth::setUser($owner);
    foreach (demoWithoutSystemName(User::query())->get() as $user) {
        if (! in_array($user->getAttribute('email'), array_keys($accounts), true)) {
            $app->make(UserRepo::class)->destroy($user, $owner->id);
        }
    }
    foreach (demoWithoutSystemName(Role::query())->get() as $role) {
        if (! in_array($role->id, $roles, true)) {
            $app->make(PermissionsRepo::class)->deleteRole($role->id);
        }
    }
}

/** Empties the content tables. Each table starts its IDs at 1 again. */
function demoClearContent(): void
{
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    foreach (DEMO_CONTENT_TABLES as $table) {
        DB::table($table)->truncate();
    }
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
}

/**
 * @param array<array-key, mixed> $item
 *
 * @return list<array{name: string, value: string}>
 */
function demoTags(array $item): array
{
    $tags = [];
    foreach (Arr::array($item, 'tags', []) as $name => $value) {
        $tags[] = ['name' => (string) $name, 'value' => is_string($value) ? $value : ''];
    }

    return $tags;
}

/**
 * @param array<array-key, mixed> $change
 *
 * @return array{name: string, html: string, changelog: string}
 */
function demoPageInput(string $name, array $change): array
{
    $markdown = implode("\n", array_filter(Arr::array($change, 'markdown'), is_string(...)));

    return ['name' => $name, 'html' => (new MarkdownToHtml($markdown))->convert(),
        'changelog' => Arr::string($change, 'changelog'),
    ];
}

/**
 * Creates one page, then each later change of its history.
 *
 * @param array<array-key, mixed> $page
 * @param array<string, User> $accounts
 * @param array<string, int> $roles
 */
function demoPage(Application $app, Entity $parent, array $page, array $accounts, array $roles): void
{
    $repository = $app->make(PageRepo::class);
    $name = Arr::string($page, 'name');
    $history = demoList($page, 'history');
    $first = array_shift($history) ?? throw new RuntimeException("The page {$name} has no history.");
    demoActAs($accounts[Arr::string($first, 'by')], Arr::string($first, 'at'));
    $created = $repository->publishDraft(
        $repository->getNewDraftPage($parent),
        [...demoPageInput($name, $first), 'tags' => demoTags($page)]
    );
    foreach ($history as $change) {
        demoActAs($accounts[Arr::string($change, 'by')], Arr::string($change, 'at'));
        $created = $repository->update($created, demoPageInput($name, $change));
    }
    demoRestrict($created, Arr::array($page, 'visible_to_roles', []), $roles);
}

/**
 * Lets only the given roles see the page. The Admin role of BookStack sees all content.
 *
 * @param array<array-key, mixed> $visibleTo
 * @param array<string, int> $roles
 */
function demoRestrict(Page $page, array $visibleTo, array $roles): void
{
    if ($visibleTo === []) {
        return;
    }
    $rows = [['role_id' => 0, 'view' => false]];
    foreach (array_filter($visibleTo, is_string(...)) as $role) {
        $rows[] = ['role_id' => $roles[$role], 'view' => true];
    }
    foreach ($rows as $row) {
        DB::table('entity_permissions')->insert([...$row, 'entity_id' => $page->id, 'entity_type' => 'page',
            'create' => false, 'update' => false, 'delete' => false,
        ]);
    }
    $page->rebuildPermissions();
}

/**
 * @param array<array-key, mixed> $item
 * @param array<string, User> $accounts
 *
 * @return array{name: string, description: string, tags: list<array{name: string, value: string}>}
 */
function demoContainer(array $item, array $accounts): array
{
    $created = Arr::array($item, 'created');
    demoActAs($accounts[Arr::string($created, 'by')], Arr::string($created, 'at'));

    return ['name' => Arr::string($item, 'name'), 'description' => Arr::string($item, 'description'),
        'tags' => demoTags($item),
    ];
}

/**
 * Creates one book with its pages and its chapters.
 *
 * @param array<array-key, mixed> $book
 * @param array<string, User> $accounts
 * @param array<string, int> $roles
 */
function demoBook(Application $app, array $book, array $accounts, array $roles): Book
{
    $created = $app->make(BookRepo::class)->create(demoContainer($book, $accounts));
    foreach (demoList($book, 'pages') as $page) {
        demoPage($app, $created, $page, $accounts, $roles);
    }
    foreach (demoList($book, 'chapters') as $chapter) {
        $parent = $app->make(ChapterRepo::class)->create(demoContainer($chapter, $accounts), $created);
        foreach (demoList($chapter, 'pages') as $page) {
            demoPage($app, $parent, $page, $accounts, $roles);
        }
    }

    return $created;
}

/**
 * Creates the shelves, each after its books.
 *
 * @param list<array<array-key, mixed>> $shelves
 * @param array<string, User> $accounts
 * @param array<string, int> $roles
 */
function demoContent(Application $app, array $shelves, array $accounts, array $roles): void
{
    foreach ($shelves as $shelf) {
        $books = [];
        foreach (demoList($shelf, 'books') as $book) {
            $books[] = demoBook($app, $book, $accounts, $roles)->id;
        }
        $app->make(BookshelfRepo::class)->create(demoContainer($shelf, $accounts), $books);
    }
}

$arguments = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], is_string(...))) : [];
if (count($arguments) !== 3) {
    fwrite(STDERR, "Usage: php scripts/demo/seed.php <instance> <accounts-file>\n");
    exit(2);
}

$app = demoBoot($arguments[1]);
$data = demoJson(__DIR__ . '/company.json');
$accountList = demoList($data, 'accounts');
$roles = demoRoles($app, demoList($data, 'roles'));
$accounts = demoAccounts($app, $accountList, $roles, demoPasswords($accountList, $arguments[2]));
demoRemoveOthers($app, $accounts, $roles);
demoClearContent();
demoContent($app, demoList($data, 'shelves'), $accounts, $roles);
Carbon::setTestNow();

printf(
    "Demonstration data of %s: %d accounts, %d pages.\n",
    Arr::string($data, 'company'),
    count($accounts),
    DB::table('entities')->where('type', '=', 'page')->count()
);
