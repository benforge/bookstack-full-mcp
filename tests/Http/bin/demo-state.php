<?php

declare(strict_types=1);

/*
 * Reads or changes the demonstration data of a disposable instance.
 *
 * Usage:
 *   php demo-state.php <instance> state    prints the state of the data as JSON
 *   php demo-state.php <instance> change   changes the data as a film does
 *
 * The state has the IDs, names, dates and authors of the accounts, roles,
 * shelves, books, chapters, pages, tags, revisions and audit log entries, the
 * entity permissions, and the pages that each account can see. It has no
 * password hash.
 */

use BookStack\Entities\Models\Page;
use BookStack\Users\Models\User;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/host.php';

$instance = httpFixtureArgument(1);
$action = httpFixtureArgument(2);

bootBookStackFixture($instance);

/**
 * The rows of one table, in the order of the given columns.
 *
 * @param list<string> $columns
 * @return list<array<array-key, mixed>>
 */
function demoRows(string $table, array $columns): array
{
    $query = DB::table($table);
    foreach ($columns as $column) {
        $query->orderBy($column);
    }
    $rows = [];
    foreach ($query->get($columns) as $row) {
        $rows[] = (array) $row;
    }

    return $rows;
}

/** @return array<string, list<mixed>> The e-mail addresses of the accounts that can see each page. */
function demoVisiblePages(): array
{
    $visible = [];
    $accounts = User::query()->get()->sortBy('id')
        ->filter(static fn (User $user): bool => $user->getAttribute('system_name') === null);
    foreach ($accounts as $user) {
        Auth::setUser($user);
        foreach (Page::query()->get()->sortBy('id') as $page) {
            $name = $page->getAttribute('name');
            if (is_string($name) && userCan('page-view', $page)) {
                $visible[$name][] = $user->getAttribute('email');
            }
        }
    }

    return $visible;
}

/** @return array<string, mixed> The accounts, the roles and their permissions. */
function demoPeople(): array
{
    $users = ['id', 'name', 'email', 'system_name', 'email_confirmed', 'created_at', 'updated_at'];
    $roles = ['id', 'display_name', 'description', 'system_name', 'created_at', 'updated_at'];

    return [
        'users' => demoRows('users', $users),
        'role_user' => demoRows('role_user', ['user_id', 'role_id']),
        'roles' => demoRows('roles', $roles),
        'role_permissions' => DB::table('permission_role')
            ->join('role_permissions', 'role_permissions.id', '=', 'permission_role.permission_id')
            ->orderBy('permission_role.role_id')->orderBy('role_permissions.name')
            ->get(['permission_role.role_id', 'role_permissions.name']),
    ];
}

/** @return iterable<object> The shelves, books, chapters and pages, with their container or page data. */
function demoEntities(): iterable
{
    return DB::table('entities')
        ->leftJoin('entity_container_data', static function (JoinClause $join): void {
            $join->on('entity_container_data.entity_id', '=', 'entities.id')
                ->on('entity_container_data.entity_type', '=', 'entities.type');
        })
        ->leftJoin('entity_page_data', 'entity_page_data.page_id', '=', 'entities.id')
        ->orderBy('entities.type')->orderBy('entities.id')
        ->get(['entities.*', 'entity_container_data.description_html', 'entity_page_data.draft',
            'entity_page_data.revision_count', 'entity_page_data.editor', 'entity_page_data.html',
            'entity_page_data.text',
        ]);
}

/** @return array<string, list<array<array-key, mixed>>> The tags, revisions, audit log and entity permissions. */
function demoHistory(): array
{
    $tags = ['id', 'entity_id', 'entity_type', 'name', 'value', 'order', 'created_at'];
    $revisions = ['id', 'page_id', 'revision_number', 'name', 'text', 'changelog', 'slug', 'book_slug',
        'created_by', 'created_at'];
    $activities = ['id', 'type', 'detail', 'user_id', 'loggable_id', 'loggable_type', 'created_at'];
    $permissions = ['entity_id', 'entity_type', 'role_id', 'view', 'create', 'update', 'delete'];

    return [
        'shelf_books' => demoRows('bookshelves_books', ['bookshelf_id', 'book_id', 'order']),
        'tags' => demoRows('tags', $tags),
        'revisions' => demoRows('page_revisions', $revisions),
        'activities' => demoRows('activities', $activities),
        'entity_permissions' => demoRows('entity_permissions', $permissions),
    ];
}

function demoState(): string
{
    $state = [
        ...demoPeople(),
        'entities' => demoEntities(),
        ...demoHistory(),
        'visible_pages' => demoVisiblePages(),
        'comments' => DB::table('comments')->count(),
        'search_terms' => DB::table('search_terms')->count(),
    ];

    return json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Changes the data as the films do: new content, a new account and role, a move, a tag, a deletion. */
function demoChange(): void
{
    $now = now();
    $book = DB::table('entities')->insertGetId(['type' => 'book', 'name' => 'Disaster recovery',
        'slug' => 'disaster-recovery', 'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::table('entity_container_data')->insert(['entity_id' => $book, 'entity_type' => 'book',
        'description' => '', 'description_html' => '',
    ]);
    $user = DB::table('users')->insertGetId(['name' => 'Dana Smith', 'email' => 'dana.smith@example.com',
        'password' => '', 'slug' => 'dana-smith', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $role = DB::table('roles')->insertGetId(['display_name' => 'Contractor', 'description' => '',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::table('role_user')->insert(['user_id' => $user, 'role_id' => $role]);
    $page = DB::table('entities')->where('type', '=', 'page')->orderBy('id')->value('id');
    DB::table('entities')->where('id', '=', $page)->update(['book_id' => $book, 'updated_at' => $now]);
    DB::table('tags')->insert(['entity_id' => $page, 'entity_type' => 'page', 'name' => 'Review',
        'value' => 'Needed', 'order' => 9,
    ]);
    DB::table('entities')->where('type', '=', 'page')->where('id', '>', $page)->limit(1)
        ->update(['deleted_at' => $now]);
    DB::table('activities')->insert(['type' => 'page_move', 'detail' => '', 'user_id' => $user,
        'loggable_id' => $page, 'loggable_type' => 'page', 'ip' => '127.0.0.1', 'created_at' => $now,
    ]);
}

if ($action === 'state') {
    echo demoState(), PHP_EOL;
} elseif ($action === 'change') {
    demoChange();
} else {
    fwrite(STDERR, "Unknown action {$action}\n");
    exit(2);
}
