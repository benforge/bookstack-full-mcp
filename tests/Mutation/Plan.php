<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use JsonException;
use stdClass;

/**
 * The kills that the control run of a batch must check, as the plan step
 * validated them from the records. The plan lives in the folder of the records
 * of the batch, in the file "control-plan.json", as an object with the list
 * "kills". The verify step compares what the control run did with this list,
 * not with the records, which a failed process can change after the plan.
 * scripts/check-mutation.sh keeps the digest of the file as a witness, in case
 * the file changes after the report check.
 */
final readonly class Plan
{
    public const string FILE = 'control-plan.json';

    /**
     * @param list<Kill> $kills
     */
    public function __construct(public array $kills)
    {
    }

    /**
     * The tests to run again, as a --filter pattern for each slot.
     *
     * @return array<int, string>
     */
    public function filters(): array
    {
        $filters = [];
        foreach ($this->kills as $kill) {
            if ($kill->test !== null) {
                $filters[$kill->slot][$kill->filter()] = $kill->filter();
            }
        }

        ksort($filters);

        return array_map(
            static fn (array $patterns): string => '/' . implode('|', $patterns) . '/',
            $filters,
        );
    }

    public function save(string $records): void
    {
        file_put_contents(
            "{$records}/" . self::FILE,
            json_encode(['kills' => array_map(
                static fn (Kill $kill): array => [
                    'slot' => $kill->slot,
                    'id' => $kill->id,
                    'status' => $kill->status,
                    'file' => $kill->file,
                    'test' => $kill->test,
                ],
                $this->kills,
            )]),
        );
    }

    /**
     * The witness of the saved plan, for a process that does not read the plan
     * file: the digest of the file as the report check saved it. An empty
     * string when the file is missing.
     */
    public static function digest(string $records): string
    {
        $file = "{$records}/" . self::FILE;
        $digest = is_file($file) ? hash_file('sha256', $file) : false;

        return $digest === false ? '' : $digest;
    }

    /**
     * @return ?self Null when the plan is missing or is not an object with a list of kills.
     */
    public static function load(string $records): ?self
    {
        $file = "{$records}/" . self::FILE;
        try {
            $data = is_file($file)
                ? json_decode((string) file_get_contents($file), false, 8, JSON_THROW_ON_ERROR)
                : null;
        } catch (JsonException) {
            return null;
        }

        $kills = [];
        foreach (self::rows($data) as $row) {
            $kill = $row instanceof stdClass ? self::kill((array) $row) : null;
            if ($kill === null) {
                return null;
            }

            $kills[] = $kill;
        }

        return new self($kills);
    }

    /**
     * @return list<mixed> The rows of the plan. A plan that is not an object with a list of kills gives a row that is not a kill.
     */
    private static function rows(mixed $data): array
    {
        $rows = $data instanceof stdClass ? ($data->kills ?? null) : null;

        return is_array($rows) ? array_values($rows) : [null];
    }

    /**
     * @param array<mixed> $row
     */
    private static function kill(array $row): ?Kill
    {
        $test = array_key_exists('test', $row) ? $row['test'] : false;

        return is_int($row['slot'] ?? null) && is_string($row['id'] ?? null) && is_int($row['status'] ?? null)
            && is_string($row['file'] ?? null) && (is_string($test) || $test === null)
            ? new Kill($row['slot'], $row['id'], $row['status'], $row['file'], $test)
            : null;
    }
}
