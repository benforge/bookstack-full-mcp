<?php

declare(strict_types=1);

// Larastan boots Testbench in each parallel PHPStan worker, and the first step links the
// Testbench application to this vendor folder. When the link is missing, each worker deletes
// it and creates it again, and a worker can read it while another deletes it.
// Run the same step once, before PHPStan starts its workers.

use Orchestra\Testbench\Foundation\Application;
use Orchestra\Testbench\Foundation\Config;

use function Orchestra\Testbench\laravel_vendor_exists;

$root = dirname(__DIR__);
require "$root/vendor/autoload.php";

$vendor = "$root/vendor";
$laravel = Config::loadFromYaml($root)['laravel'];
$app = Application::createVendorSymlink(is_string($laravel) ? $laravel : null, $vendor);
if (! laravel_vendor_exists($app, $vendor)) {
    fwrite(STDERR, 'Cannot link ' . $app->basePath('vendor') . " to $vendor.\n");
    exit(1);
}
