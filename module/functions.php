<?php

declare(strict_types=1);

/*
 * Entry point of the BookStack Full MCP module for the BookStack logical theme system.
 */

use BookStack\Facades\Theme;
use BookStack\Theming\ThemeEvents;
use BookStackFullMcp\Console\InstallCommand;
use BookStackFullMcp\Console\PurgeCommand;
use BookStackFullMcp\Console\RevokeCommand;
use BookStackFullMcp\Module\AccountDeletion;
use BookStackFullMcp\Module\Bootstrap;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;

require __DIR__ . '/vendor/autoload.php';

Theme::listen(ThemeEvents::APP_BOOT, static function (Application $app): void {
    Bootstrap::boot($app, __DIR__);
});

Theme::listen(ThemeEvents::ROUTES_REGISTER_WEB_AUTH, static function (Router $router): void {
    Bootstrap::consentRoutes($router);
});

Theme::listen(ThemeEvents::ACTIVITY_LOGGED, static function (string $type, mixed $detail): void {
    AccountDeletion::handle($type, $detail);
});

Theme::registerCommand(new InstallCommand());
Theme::registerCommand(new RevokeCommand());
Theme::registerCommand(new PurgeCommand());
