<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\HostMutation;
use BookStackFullMcp\Tests\Http\Support\Http;

pest()->in('Http')
    ->beforeEach(function (): void {
        Http::useNewSourceAddress();
        HostMutation::beforeTest();
    })
    ->afterEach(fn () => HostMutation::afterTest());

HostMutation::serialFirstRun();
