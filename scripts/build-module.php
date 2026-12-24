<?php

declare(strict_types=1);

/*
 * Builds the module folder for one BookStack host.
 *
 * The folder holds the module files, the distributed code of src/ and a
 * vendor folder with only the production packages that the host does not
 * provide. The packages of the host are declared as replaced, so Composer
 * keeps the versions of the host lock file and installs nothing over them.
 * The development tools of the repository are never installed.
 *
 * Composer resolves the packages for PHP 8.3, the lowest version that the
 * distributed code supports, so the same build runs on PHP 8.3, 8.4 and 8.5.
 *
 * Usage: php scripts/build-module.php <bookstack-folder> <output-folder>
 */

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/build-module.php <bookstack-folder> <output-folder>\n");
    exit(2);
}

[, $host, $output] = $argv;
$repository = dirname(__DIR__);

$installed = json_decode((string) file_get_contents($host . '/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
$manifest = json_decode((string) file_get_contents($repository . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

if (!empty($installed['dev'])) {
    fwrite(STDERR, "The host has development packages. Install it with \"composer install --no-dev\".\n");
    exit(2);
}

$replace = [];
$provide = [];

foreach ($installed['packages'] as $package) {
    $replace[$package['name']] = $package['version_normalized'];

    foreach ($package['replace'] ?? [] as $name => $constraint) {
        $replace[$name] = $constraint === 'self.version' ? $package['version_normalized'] : $constraint;
    }

    foreach ($package['provide'] ?? [] as $name => $constraint) {
        $provide[$name] = $constraint === 'self.version' ? $package['version_normalized'] : $constraint;
    }
}

if (is_dir($output)) {
    fwrite(STDERR, "The output folder exists already: $output\n");
    exit(2);
}

mkdir($output, 0755, true);

$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        mkdir($to, 0755, true);

        foreach (scandir($from) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $copy($from . '/' . $entry, $to . '/' . $entry);
            }
        }

        return;
    }

    copy($from, $to);
};

foreach (['bookstack-module.json', 'functions.php', 'templates'] as $entry) {
    $copy($repository . '/module/' . $entry, $output . '/' . $entry);
}

$copy($repository . '/src', $output . '/src');
$copy($repository . '/LICENSE', $output . '/LICENSE');

$moduleManifest = [
    'name' => $manifest['name'],
    'description' => $manifest['description'],
    'type' => 'project',
    'license' => $manifest['license'],
    'require' => $manifest['require'],
    'replace' => $replace,
    'provide' => $provide,
    'autoload' => $manifest['autoload'],
    'config' => [
        'allow-plugins' => false,
        'optimize-autoloader' => true,
        'platform' => ['php' => '8.3.0'],
        'sort-packages' => true,
    ],
    'minimum-stability' => 'stable',
];

file_put_contents($output . '/composer.json', json_encode($moduleManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

$command = sprintf(
    'cd %s && composer update --no-dev --no-interaction --no-progress --no-plugins --no-scripts 2>&1',
    escapeshellarg($output),
);

passthru($command, $exit);

if ($exit !== 0) {
    fwrite(STDERR, "Composer could not resolve the module packages on this host.\n");
    exit(1);
}

echo "Module built in $output\n";
