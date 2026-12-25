<?php

declare(strict_types=1);

/*
 * Creates or removes a draft page in the test instance, as the BookStack
 * editor does when an account starts a new page. BookStack shows a draft to
 * its owner only.
 *
 * Usage:
 *   php new-draft.php <instance> create <user-id> <book-id>   prints the draft ID
 *   php new-draft.php <instance> destroy <page-id>
 */

[, $instance, $action] = $argv;

require $instance . '/vendor/autoload.php';
$app = require $instance . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if ($action === 'create') {
    Illuminate\Support\Facades\Auth::login(BookStack\Users\Models\User::query()->findOrFail((int) $argv[3]));
    $book = BookStack\Entities\Models\Book::query()->findOrFail((int) $argv[4]);
    echo $app->make(BookStack\Entities\Repos\PageRepo::class)->getNewDraftPage($book)->id;
} elseif ($action === 'destroy') {
    $page = BookStack\Entities\Models\Page::query()->findOrFail((int) $argv[3]);
    $app->make(BookStack\Entities\Tools\TrashCan::class)->destroyEntity($page);
} else {
    fwrite(STDERR, "Unknown action $action\n");
    exit(2);
}
