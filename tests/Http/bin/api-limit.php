<?php

declare(strict_types=1);

/*
 * Fills or clears the BookStack API request count of a client address in the
 * cache of the test instance. A full count makes the "api" middleware group
 * refuse each API request from the address with HTTP 429 for 60 s, as after
 * API_REQUESTS_PER_MIN requests. The limit of the group runs before the
 * authentication of the API token, so Laravel ThrottleRequests counts the
 * requests of the address: the key is the SHA-1 of "<route domain>|<address>",
 * and the API routes have no domain. The fill starts a new window of 60 s:
 * the window of the requests that prepare the test can end sooner.
 *
 * Usage: php api-limit.php <instance> <client-address> <fill|clear>
 */

require_once __DIR__ . '/host.php';

$instance = httpFixtureArgument(1);
$address = httpFixtureArgument(2);
$action = httpFixtureArgument(3);

bootBookStackFixture($instance);

$key = sha1('|' . $address);
$limit = config('api.requests_per_minute');

Illuminate\Support\Facades\RateLimiter::clear($key);

match ($action) {
    'fill' => Illuminate\Support\Facades\RateLimiter::increment($key, 60, is_numeric($limit) ? intval($limit) : 0),
    'clear' => null,
    default => throw new InvalidArgumentException("Unknown action $action."),
};
