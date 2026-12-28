<?php

declare(strict_types=1);

/*
 * Logs a "user_update" activity in the test instance whose detail is the
 * account with the given ID.
 *
 * Usage:
 *   php user-activity.php <instance> <user-id>
 */

use BookStack\Activity\ActivityType;
use BookStack\Facades\Activity;
use BookStack\Users\Models\User;

require_once __DIR__ . '/../bin/host.php';

bootBookStackFixture(httpFixtureArgument(1));

Activity::add(ActivityType::USER_UPDATE, User::query()->findOrFail((int) httpFixtureArgument(2)));
