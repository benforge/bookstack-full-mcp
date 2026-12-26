<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\CimdCache;
use BookStackFullMcp\Tests\Http\Support\HostMutation;
use BookStackFullMcp\Tests\Http\Support\Http;

pest()->in('Http')
    ->beforeEach(function (): void {
        Http::useNewSourceAddress();
        CimdCache::forgetAll();
        HostMutation::beforeTest();
    })
    ->afterEach(fn () => HostMutation::afterTest());

HostMutation::serialFirstRun();
