<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;
use RuntimeException;

/**
 * An empty BookStack instance with the module, where scripts/demo/seed.php
 * creates the data of the demonstration films twice.
 *
 * The instance is a copy of the test instance in the same schema, with a
 * table prefix of its own: a new prefix for each run, that no table of the
 * schema has. So the test creates and drops only its own tables, also when
 * the demonstration bench or another bench uses the same schema. Between the
 * two runs of the script, the data changes as the films change it.
 *
 * Each command gets the schema of the test instance. A Pest worker of a
 * parallel run has no DB_DATABASE, and its schema is not the schema of the
 * other workers.
 */
final class DemoCompany
{
    private static ?self $instance = null;

    private static ?string $prefix = null;

    /**
     * @param array<array-key, mixed> $first
     * @param array<array-key, mixed> $second
     */
    private function __construct(public readonly array $first, public readonly array $second)
    {
    }

    public static function get(): self
    {
        if (self::$instance instanceof self) {
            return self::$instance;
        }

        self::run(self::repository(), ['rm', '-rf', self::folder()]);
        $copy = self::copy();
        self::run($copy, ['php', 'artisan', 'migrate', '--force']);
        self::run($copy, ['php', 'artisan', 'bookstack-full-mcp:install']);
        $accounts = self::folder() . '/accounts.json';
        self::seed($accounts);
        $first = self::state();
        self::run(self::repository(), ['php', 'tests/Http/bin/demo-state.php', $copy, 'change']);
        self::seed($accounts);

        return self::$instance = new self($first, self::state());
    }

    /**
     * The rows of one part of the first state, for example "users".
     *
     * @return list<array<array-key, mixed>>
     */
    public function rows(string $part): array
    {
        return array_values(array_filter(Json::array($this->first, $part), is_array(...)));
    }

    /**
     * The entities of one type, by name.
     *
     * @return array<string, array<array-key, mixed>>
     */
    public function entities(string $type): array
    {
        $entities = [];
        foreach ($this->rows('entities') as $entity) {
            if (Json::string($entity, 'type') === $type) {
                $entities[Json::string($entity, 'name')] = $entity;
            }
        }

        return $entities;
    }

    /**
     * The values of one column of the rows of one part that match the given column values.
     *
     * @param array<string, mixed> $where
     *
     * @return list<mixed>
     */
    public function column(string $part, string $column, array $where = []): array
    {
        $values = [];
        foreach ($this->rows($part) as $row) {
            $differences = array_filter(
                $where,
                static fn (mixed $value, string $key): bool => ($row[$key] ?? null) !== $value,
                ARRAY_FILTER_USE_BOTH,
            );
            if ($differences === []) {
                $values[] = $row[$column] ?? null;
            }
        }

        return $values;
    }

    /** The private file of the account passwords. */
    public static function accountsFile(): string
    {
        return self::folder() . '/accounts.json';
    }

    public static function remove(): void
    {
        self::run(self::repository(), ['php', 'tests/Http/bin/drop-tables.php', self::prefix()]);
        self::run(self::repository(), ['rm', '-rf', self::folder()]);
    }

    /** The table prefix of this run. It stays short: MySQL limits an index name to 64 characters. */
    public static function prefix(): string
    {
        if (self::$prefix !== null) {
            return self::$prefix;
        }

        $prefix = 'bsfm_' . bin2hex(random_bytes(2)) . '_';
        $database = Fixtures::get()->database();
        $statement = Database::pdo()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE ?');
        $statement->execute([$database['name'], str_replace('_', '\\_', $prefix) . '%']);
        if ($statement->fetchColumn() !== 0) {
            throw new RuntimeException(sprintf('The schema already has tables with the prefix %s. Run the test again.', $prefix));
        }

        return self::$prefix = $prefix;
    }

    private static function folder(): string
    {
        return Fixtures::get()->runPath() . '/demo';
    }

    private static function repository(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function copy(): string
    {
        $copy = self::folder() . '/instance';
        self::run(self::repository(), ['mkdir', '-m', '700', self::folder()]);
        self::run(self::repository(), ['cp', '-a', Fixtures::get()->instancePath(), $copy]);
        $environment = (string) file_get_contents($copy . '/.env');
        $environment = (string) preg_replace('/^DB_TABLE_PREFIX=.*$/m', 'DB_TABLE_PREFIX=' . self::prefix(), $environment);
        file_put_contents($copy . '/.env', $environment);

        return $copy;
    }

    private static function seed(string $accounts): void
    {
        $copy = self::folder() . '/instance';
        self::run(self::repository(), ['php', 'scripts/demo/seed.php', $copy, $accounts]);
    }

    /** @return array<array-key, mixed> */
    private static function state(): array
    {
        $copy = self::folder() . '/instance';
        $output = self::run(self::repository(), ['php', 'tests/Http/bin/demo-state.php', $copy, 'state']);
        $state = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        return is_array($state) ? $state : throw new RuntimeException('The demonstration state is not a JSON object.');
    }

    /** @return array<string, string> The database settings of the test instance, with the prefix of this run. */
    private static function environment(): array
    {
        $database = Fixtures::get()->database();

        return [
            'DB_HOST' => $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => $database['name'],
            'DB_USERNAME' => $database['user'],
            'DB_TABLE_PREFIX' => self::prefix(),
        ];
    }

    /** @param list<string> $command */
    private static function run(string $folder, array $command): string
    {
        $result = (new PendingProcess(new Factory()))
            ->path($folder)
            ->env(self::environment())
            ->timeout(300)
            ->run($command);

        if (! $result->successful()) {
            throw new RuntimeException(sprintf(
                '%s exited with %d: %s',
                implode(' ', array_slice($command, 0, 3)),
                $result->exitCode() ?? -1,
                substr($result->output() . $result->errorOutput(), -1500)
            ));
        }

        return $result->output();
    }
}
