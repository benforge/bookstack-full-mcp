<?php

declare(strict_types=1);

namespace BookStackFullMcp\Module;

use Defuse\Crypto\Key;
use JsonException;
use stdClass;

/**
 * The private data of the module: settings and encryption key.
 *
 * The folder is in the BookStack storage folder, outside the module folder,
 * so the BookStack installer can replace the module and keep this data.
 * Only the install command creates the files.
 */
final class DataFolder
{
    public const string SETTINGS = 'settings.json';

    public const string ENCRYPTION_KEY = 'encryption.key';

    private ?Settings $settings = null;

    public function __construct(public readonly string $path) {}

    public function file(string $name): string
    {
        return $this->path . '/' . $name;
    }

    /**
     * @throws InvalidSettings
     */
    public function settings(): Settings
    {
        if ($this->settings instanceof Settings) {
            return $this->settings;
        }

        $content = $this->readPrivateFile(self::SETTINGS, 'the settings file is missing; run "php artisan bookstack-full-mcp:install"');

        try {
            $settings = $this->decodeSettings($content);
        } catch (JsonException) {
            throw InvalidSettings::because('the settings file is not valid JSON');
        }

        return $this->settings = Settings::fromArray($settings);
    }

    /**
     * Decodes the settings into arrays, but keeps the disabled families as an
     * object when the file holds one: an array cannot tell {} from [].
     *
     * @return array<array-key, mixed>
     *
     * @throws JsonException
     */
    private function decodeSettings(string $content): array
    {
        $settings = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

        if (!is_array($settings)) {
            return [];
        }

        $objects = $this->decodeObjects($content);

        if ($objects instanceof stdClass && ($objects->disabled_tool_families ?? null) instanceof stdClass) {
            $settings['disabled_tool_families'] = $objects->disabled_tool_families;
        }

        return $settings;
    }

    /**
     * Decodes the settings into objects. PHP cannot do it when a property name
     * starts with NUL, although the JSON is valid: the file then stays as
     * arrays only.
     */
    private function decodeObjects(string $content): mixed
    {
        try {
            return json_decode($content, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    public function encryptionKey(): Key
    {
        $content = $this->readPrivateFile(self::ENCRYPTION_KEY, 'the encryption key is missing; run "php artisan bookstack-full-mcp:install"');

        return Key::loadFromAsciiSafeString(trim($content));
    }

    private function readPrivateFile(string $name, string $reason): string
    {
        $path = $this->file($name);
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($content === false) {
            throw InvalidSettings::because($reason);
        }

        return $content;
    }

    /**
     * Writes a private file once. An existing file stays as it is.
     *
     * @return bool true when the file was created
     */
    public function createOnce(string $name, string $content): bool
    {
        $file = $this->file($name);

        if (is_file($file)) {
            return false;
        }

        $umask = umask(0077);

        try {
            file_put_contents($file, $content, LOCK_EX);
        } finally {
            umask($umask);
        }

        return true;
    }

    /**
     * @return bool true when the folder was created
     */
    public function createFolder(): bool
    {
        if (is_dir($this->path)) {
            return false;
        }

        mkdir($this->path, 0700, true);
        chmod($this->path, 0700);

        return true;
    }
}
