<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use JsonException;

/**
 * The kills that the control run of a batch must check, as the plan step
 * validated them from the records. The plan lives in the folder of the records
 * of the batch, in the file "control-plan.json". The verify step compares what
 * the control run did with this list, not with the records, which a failed
 * process can change after the plan.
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
            static fn (array $patterns): string => implode('|', $patterns),
            $filters,
        );
    }

    public function save(string $records): void
    {
        file_put_contents(
            "{$records}/" . self::FILE,
            json_encode(array_map(
                static fn (Kill $kill): array => [
                    'slot' => $kill->slot,
                    'id' => $kill->id,
                    'file' => $kill->file,
                    'test' => $kill->test,
                ],
                $this->kills,
            )),
        );
    }

    /**
     * @return ?self Null when the plan is missing or is not a list of kills.
     */
    public static function load(string $records): ?self
    {
        $file = "{$records}/" . self::FILE;
        try {
            $rows = is_file($file)
                ? json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR)
                : null;
        } catch (JsonException) {
            return null;
        }

        $kills = [];
        foreach (is_array($rows) ? $rows : [null] as $row) {
            $kill = is_array($row) ? self::kill($row) : null;
            if ($kill === null) {
                return null;
            }

            $kills[] = $kill;
        }

        return new self($kills);
    }

    /**
     * @param array<mixed> $row
     */
    private static function kill(array $row): ?Kill
    {
        $test = array_key_exists('test', $row) ? $row['test'] : false;

        return is_int($row['slot'] ?? null) && is_string($row['id'] ?? null)
            && is_string($row['file'] ?? null) && (is_string($test) || $test === null)
            ? new Kill($row['slot'], $row['id'], $row['file'], $test)
            : null;
    }
}
