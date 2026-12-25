<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\HostMutation;

pest()->in('Http')
    ->beforeEach(fn () => HostMutation::beforeTest())
    ->afterEach(fn () => HostMutation::afterTest());

HostMutation::serialFirstRun();
