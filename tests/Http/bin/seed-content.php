<?php

declare(strict_types=1);

/*
 * Creates the test roles, accounts and content through the native BookStack
 * REST API, then writes the fixture file that the HTTP checks read.
 * Passwords are random test values. Nothing secret is printed.
 *
 * Usage: php seed-content.php <base-url> <admin-token-file> <fixtures-file> <cimd-origin> <instance-path> <run-path> <route-cache> <untrusted-cimd-origin> <slow-cimd-origin>
 */

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/host.php';

$baseUrl = httpFixtureArgument(1);
$tokenFile = httpFixtureArgument(2);
$output = httpFixtureArgument(3);
$cimdOrigin = httpFixtureArgument(4);
$instancePath = httpFixtureArgument(5);
$runPath = httpFixtureArgument(6);
$routeCache = httpFixtureArgument(7);
$untrustedCimdOrigin = httpFixtureArgument(8);
$slowCimdOrigin = httpFixtureArgument(9);
$authorization = json_decode((string) file_get_contents($tokenFile), true, flags: JSON_THROW_ON_ERROR);
$adminToken = is_array($authorization) ? ($authorization['token'] ?? null) : null;

if (! is_string($adminToken) || $adminToken === '') {
    throw new RuntimeException('The native API token file does not contain a token.');
}

/**
 * @param non-empty-string $method
 * @param array<string, mixed> $body
 *
 * @return array<array-key, mixed>
 */
function api(string $baseUrl, string $token, string $method, string $path, array $body = []): array
{
    $curl = curl_init($baseUrl . '/api/' . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
    ]);
    if ($body !== []) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }

    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    if ($status >= 300 || ! is_string($response)) {
        fwrite(STDERR, "$method /api/$path -> $status\n");
        exit(1);
    }

    $result = $status === 204 ? [] : json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($result)) {
        throw new RuntimeException("Expected a JSON array or object from $method /api/$path.");
    }

    return $result;
}

/** @param array<array-key, mixed> $result */
function fixtureId(array $result): int
{
    $id = $result['id'] ?? null;
    return is_int($id) ? $id : throw new RuntimeException('The test fixture response has no integer id.');
}

$viewPermissions = ['access-api', 'book-view-all', 'bookshelf-view-all', 'chapter-view-all', 'page-view-all'];
$contentPermissions = [...$viewPermissions, 'page-create-all', 'page-update-all', 'page-delete-all'];
$chapterPermissions = ['chapter-create-all', 'chapter-update-all', 'chapter-delete-all'];

$organizationPermissions = [
    'book-create-all', 'book-update-all', 'book-delete-all',
    'bookshelf-create-all', 'bookshelf-update-all', 'bookshelf-delete-all',
];

$attachmentPermissions = ['attachment-create-all', 'attachment-update-all', 'attachment-delete-all'];
// BookStack moves an image in base64 of a page to the gallery only for an account with the image-create-all right.
$imagePermissions = ['image-create-all', 'image-update-all', 'image-delete-all'];
$commentPermissions = ['comment-create-all', 'comment-update-all', 'comment-delete-all'];

$roles = [];
foreach ([
    'writer' => ['HTTP Writer', [...$contentPermissions, ...$chapterPermissions, ...$organizationPermissions, ...$attachmentPermissions, ...$imagePermissions, ...$commentPermissions, 'content-export']],
    'second' => ['HTTP Second', [...$contentPermissions, ...$commentPermissions, 'content-export']],
    'revocable' => ['HTTP Revocable', $contentPermissions],
    // Sees the content but cannot create, update or delete a page.
    'reader' => ['HTTP Reader', $viewPermissions],
    'recycler' => ['HTTP Recycler', [...$viewPermissions, 'settings-manage', 'restrictions-manage-all']],
    'settings' => ['HTTP Settings', [...$viewPermissions, 'settings-manage']],
    'rolemanager' => ['HTTP Role Manager', ['access-api', 'user-roles-manage', 'settings-manage', 'users-manage']],
    'rolemember' => ['HTTP Role Member', ['access-api', 'book-view-all']],
    'auditor' => ['HTTP Auditor', ['access-api', 'settings-manage', 'users-manage']],
    'restrictions' => ['HTTP Restrictions', [...$viewPermissions, 'restrictions-manage-all']],
    // Sees the content, creates pages, but updates and deletes only its own pages.
    'owner' => ['HTTP Owner', [...$viewPermissions, 'page-create-all', 'page-update-own', 'page-delete-own', 'comment-create-all']],
    // Change pages and chapters everywhere. The move checks remove the rights
    // of one role on the destination book, and of the other on the source book.
    'source' => ['HTTP Source', [...$contentPermissions, ...$chapterPermissions]],
    'destination' => ['HTTP Destination', [...$contentPermissions, ...$chapterPermissions]],
    // Views revisions, and edits and deletes pages. The page of the HTTP Writer role stays hidden.
    'historian' => ['HTTP Historian', [...$contentPermissions, 'revision-view-all']],
    // Views revisions, but cannot edit or delete a page.
    'reviewer' => ['HTTP Reviewer', [...$viewPermissions, 'revision-view-all']],
    // Imports ZIP files, and creates books, chapters and pages everywhere.
    'importer' => ['HTTP Importer', [...$contentPermissions, ...$chapterPermissions, 'book-create-all', 'content-import']],
    // Imports ZIP files, but cannot create content.
    'importview' => ['HTTP Import Viewer', [...$viewPermissions, 'content-import']],
    // Manages accounts. Only the account tests use these roles and their accounts.
    'usermanager' => ['HTTP User Manager', ['access-api', 'users-manage']],
    // The account tests remove users-manage from this role.
    'userlosing' => ['HTTP User Losing', ['access-api', 'users-manage']],
    // The account tests remove this role from its own account, which keeps the API access of usersapi.
    'userself' => ['HTTP User Self', ['users-manage']],
    'usersapi' => ['HTTP User API', ['access-api']],
    // Uses the API but cannot manage accounts.
    'userdenied' => ['HTTP User Denied', ['access-api']],
] as $key => [$name, $permissions]) {
    $roles[$key] = fixtureId(api($baseUrl, $adminToken, 'POST', 'roles', [
        'display_name' => $name,
        'description' => 'Role of the BookStack Full MCP HTTP checks',
        'permissions' => $permissions,
    ]));
}

$users = [];
// Only TokenLifecycleTest can revoke all clients of this account.
$reader = $roles['reader'] ?? throw new RuntimeException('Missing reader role.');
foreach ($roles + ['revocation' => $reader] as $key => $roleId) {
    $password = bin2hex(random_bytes(12));
    $email = "http-$key@example.test";
    $user = api($baseUrl, $adminToken, 'POST', 'users', [
        'name' => 'HTTP ' . ucfirst($key),
        'email' => $email,
        'password' => $password,
        'roles' => [$roleId],
        'send_invite' => false,
    ]);
    $users[$key] = ['id' => fixtureId($user), 'email' => $email, 'password' => $password];
}

// No account uses the registration role during the checks.
$roles['registration'] = fixtureId(api($baseUrl, $adminToken, 'POST', 'roles', ['display_name' => 'HTTP Registration']));

// The account that removes its own role keeps the API access of its second role.
api($baseUrl, $adminToken, 'PUT', 'users/' . ($users['userself']['id'] ?? throw new RuntimeException('Missing userself account.')), [
    'roles' => [$roles['userself'] ?? throw new RuntimeException('Missing userself role.'), $roles['usersapi'] ?? throw new RuntimeException('Missing usersapi role.')],
]);

$book = api($baseUrl, $adminToken, 'POST', 'books', ['name' => 'HTTP Checks Book']);
$secondBook = api($baseUrl, $adminToken, 'POST', 'books', ['name' => 'HTTP Checks Second Book']);
$chapter = api($baseUrl, $adminToken, 'POST', 'chapters', ['book_id' => fixtureId($secondBook), 'name' => 'HTTP Checks Chapter']);
$shared = api($baseUrl, $adminToken, 'POST', 'pages', [
    'book_id' => fixtureId($book),
    'name' => 'Shared test page',
    'html' => '<p>Visible to every test role.</p>',
]);
$writerOnly = api($baseUrl, $adminToken, 'POST', 'pages', [
    'book_id' => fixtureId($book),
    'name' => 'Writer only test page',
    'html' => '<p>Visible to the HTTP Writer role only.</p>',
    'tags' => [
        ['name' => 'MCP topic', 'value' => 'restricted'],
        ['name' => 'MCP hidden', 'value' => 'private'],
    ],
]);

// Similar pages inside the target chapter, outside it, and outside the book.
$scopedPages = [];
foreach ([
    'first' => ['chapter_id' => fixtureId($chapter)],
    'second' => ['chapter_id' => fixtureId($chapter)],
    'same_book' => ['book_id' => fixtureId($secondBook)],
    'other_book' => ['book_id' => fixtureId($book)],
] as $key => $parent) {
    $scopedPages[$key] = fixtureId(api($baseUrl, $adminToken, 'POST', 'pages', $parent + [
        'name' => 'Scopefixture ' . $key,
        'html' => '<p>Scoped search fixture.</p>',
        'tags' => [
            ['name' => 'MCP topic', 'value' => $key === 'second' ? 'public' : 'shared'],
            ['name' => 'MCP category', 'value' => 'shared'],
        ],
    ]));
}

// Only the admin sees the hidden book and the hidden chapter of the visible book.
$hiddenBook = api($baseUrl, $adminToken, 'POST', 'books', ['name' => 'HTTP Checks Hidden Book']);
$hiddenChapter = api($baseUrl, $adminToken, 'POST', 'chapters', ['book_id' => fixtureId($book), 'name' => 'HTTP Checks Hidden Chapter']);

$none = ['view' => false, 'create' => false, 'update' => false, 'delete' => false];
api($baseUrl, $adminToken, 'PUT', 'content-permissions/page/' . fixtureId($writerOnly), [
    'fallback_permissions' => ['inheriting' => false] + $none,
    'role_permissions' => [['role_id' => $roles['writer'] ?? throw new RuntimeException('Missing writer role.'), 'view' => true] + $none],
]);
foreach (['book' => fixtureId($hiddenBook), 'chapter' => fixtureId($hiddenChapter)] as $type => $id) {
    api($baseUrl, $adminToken, 'PUT', 'content-permissions/' . $type . '/' . $id, [
        'fallback_permissions' => ['inheriting' => false] + $none,
    ]);
}

// The REST API does not upload avatars or site logos.
$app = bootBookStackFixture($instancePath);
DB::table('settings')->updateOrInsert(['setting_key' => 'registration-role'], ['value' => (string) $roles['registration']]);
$images = $app->make(BookStack\Uploads\ImageService::class);
$avatar = $images->saveNew('avatar.png', (string) file_get_contents($instancePath . '/public/user_avatar.png'), 'user');
$writerId = $users['writer']['id'] ?? throw new RuntimeException('Missing writer account.');
BookStack\Users\Models\User::query()->whereKey($writerId)->update(['image_id' => $avatar->id]);
$images->saveNew('logo.png', (string) file_get_contents($instancePath . '/public/logo.png'), 'system');

$fixtures = [
    'base_url' => $baseUrl,
    'instance_path' => $instancePath,
    'run_path' => $runPath,
    'route_cache' => $routeCache === '1',
    'php_version' => PHP_VERSION,
    // The document registers http://127.0.0.1/callback without a port. The
    // client listens on an ephemeral port, as native clients do.
    'cimd' => ['origin' => $cimdOrigin, 'redirect_uri' => 'http://127.0.0.1:53682/callback'],
    // An allowed origin whose certificate the instance does not trust.
    'untrusted_cimd' => ['origin' => $untrustedCimdOrigin],
    // An allowed origin whose TCP connection and TLS handshake end late.
    'slow_cimd' => ['origin' => $slowCimdOrigin],
    // The settings register http://localhost/callback for this client.
    'preregistered' => ['client_id' => 'bsfm-http-preregistered', 'redirect_uri' => 'http://localhost:49152/callback'],
    // A second preregistered client with an HTTPS redirect URI. Its client_id
    // differs from the first one only by case.
    'web_preregistered' => ['client_id' => 'BSFM-HTTP-PREREGISTERED', 'redirect_uri' => 'https://client.example.test/callback'],
    'admin_token' => $adminToken,
    'database' => [
        'host' => getenv('DB_HOST'),
        'port' => (int) getenv('DB_PORT'),
        'name' => getenv('DB_DATABASE'),
        'user' => getenv('DB_USERNAME'),
        'prefix' => getenv('DB_TABLE_PREFIX'),
    ],
    'content_permissions' => $contentPermissions,
    'roles' => $roles,
    // The failed login test needs credentials for an account that does not exist.
    'users' => $users + ['absent' => ['email' => 'absent@example.test', 'password' => bin2hex(random_bytes(12))]],
    'book_id' => fixtureId($book),
    'second_book_id' => fixtureId($secondBook),
    'chapter_id' => fixtureId($chapter),
    'hidden' => ['book' => fixtureId($hiddenBook), 'chapter' => fixtureId($hiddenChapter)],
    'pages' => ['shared' => fixtureId($shared), 'writer_only' => fixtureId($writerOnly)] + $scopedPages,
];

$umask = umask(0077);
file_put_contents($output, json_encode($fixtures, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
umask($umask);

echo 'Seeded ' . count($roles) . ' roles, ' . count($users) . ' accounts, 3 books, 2 chapters and 6 pages. Fixtures written to a private file.' . PHP_EOL;
