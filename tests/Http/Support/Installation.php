<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * What tests/Http/bin/setup.sh recorded while it installed the module.
 */
final class Installation
{
    private static ?self $instance = null;

    /**
     * @param array<array-key, mixed> $data
     */
    private function __construct(private readonly array $data) {}

    public static function get(): self
    {
        if (self::$instance instanceof self) {
            return self::$instance;
        }

        $file = Fixtures::get()->runPath() . '/install.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (!is_array($data)) {
            throw new RuntimeException(sprintf('The module was not installed: %s is missing.', $file));
        }

        return self::$instance = new self($data);
    }

    /**
     * @return list<mixed>
     */
    public function tablesBeforeInstall(): array
    {
        return array_values(Json::array($this->data, 'tables_before_install'));
    }

    public function firstInstallOutput(): string
    {
        return Json::string($this->data, 'first_install');
    }

    public function secondInstallOutput(): string
    {
        return Json::string($this->data, 'second_install');
    }

    public function baseLockHash(): string
    {
        return Json::string($this->data, 'base_lock_sha256');
    }

    public function moduleZip(): string
    {
        return Json::string($this->data, 'module_zip');
    }

    /**
     * The folder where the module data lives: settings, keys.
     */
    public function dataPath(): string
    {
        return Fixtures::get()->instancePath() . '/storage/bookstack-full-mcp';
    }

    /**
     * The folder of the installed module in the theme.
     */
    public function moduleFolder(): string
    {
        $pattern = Fixtures::get()->instancePath() . '/themes/*/modules/*/bookstack-module.json';

        $manifests = glob($pattern);

        foreach ($manifests === false ? [] : $manifests as $manifest) {
            $metadata = json_decode((string) file_get_contents($manifest), true);

            if (is_array($metadata) && ($metadata['name'] ?? null) === 'BookStack Full MCP') {
                return dirname($manifest);
            }
        }

        throw new RuntimeException('The module folder is not in the theme.');
    }

    /**
     * Package names and versions of a Composer vendor folder.
     *
     * @return array<string, string>
     */
    public function installedPackages(string $root): array
    {
        $file = $root . '/vendor/composer/installed.json';
        $installed = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $packages = [];

        foreach (is_array($installed) ? Json::array($installed, 'packages') : [] as $package) {
            if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                $packages[$package['name']] = $package['version'];
            }
        }

        return $packages;
    }
}
