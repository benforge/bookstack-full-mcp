<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Conformance;

/** @phpstan-import-type Check from Reports */
final readonly class ScenarioChecks
{
    /**
     * @param array<string, string> $failed
     * @param array<string, string> $stale
     * @param array<string, string> $ignored
     */
    public function __construct(
        public array $failed,
        public array $stale,
        public array $ignored,
        public ?string $other,
        public int $passed,
        public int $warnings,
    ) {
    }

    /**
     * @param list<Check> $checks
     * @param array<array-key, mixed> $ignore
     */
    public static function summarize(string $scenario, array $checks, array $ignore): self
    {
        $byCategory = ['stale' => [], 'ignored' => [], 'failed' => []];
        $other = null;
        $count = ['SUCCESS' => 0, 'WARNING' => 0];
        foreach ($checks as $check) {
            ['id' => $id, 'status' => $status] = $check;
            $reason = $ignore[$id] ?? null;
            $other ??= self::firstNonSkip($scenario, $check);
            $category = self::category($status, $reason);
            if ($category !== null) {
                $byCategory[$category][$id] = $category === 'ignored' && is_string($reason) ? sprintf('%s (%s)', $id, $reason) : $id;
            } elseif (isset($count[$status])) {
                ++$count[$status];
            }
        }

        return new self($byCategory['failed'], $byCategory['stale'], $byCategory['ignored'], $other, $count['SUCCESS'], $count['WARNING']);
    }

    /** @param Check $check */
    private static function firstNonSkip(string $scenario, array $check): ?string
    {
        return Reports::isSkipSignal($scenario, $check) ? null : $check['id'];
    }

    /** @return 'stale'|'ignored'|'failed'|null */
    private static function category(string $status, mixed $reason): ?string
    {
        return match ($status) {
            'SUCCESS' => is_string($reason) ? 'stale' : null,
            'FAILURE' => is_string($reason) ? 'ignored' : 'failed',
            default => null,
        };
    }
}
