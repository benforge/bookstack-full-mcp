<?php

declare(strict_types=1);

/*
 * Logs a "user_delete" activity in the test instance whose detail is a role,
 * not an account. The role is not saved: it only has the given ID.
 *
 * Usage:
 *   php log-activity.php <instance> <role-id>
 */

require_once __DIR__ . '/host.php';

$instance = httpFixtureArgument(1);
$roleId = (int) httpFixtureArgument(2);

bootBookStackFixture($instance);

$role = new BookStack\Users\Models\Role();
$role->forceFill(['id' => $roleId, 'display_name' => 'HTTP not an account']);
BookStack\Facades\Activity::add(BookStack\Activity\ActivityType::USER_DELETE, $role);
