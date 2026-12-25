<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Conformance;

/** @phpstan-import-type Row from Verdict */
final class VerdictTable
{
    /**
     * @param array<string, list<Row>> $legs
     */
    public static function markdown(string $profile, array $legs, bool $public = false): string
    {
        $lines = [
            '### MCP conformance ' . $profile,
            '',
            '| Leg | Scenario | Verdict | Control |' . ($public ? '' : ' Detail |'),
            '| --- | --- | --- | --- |' . ($public ? '' : ' --- |'),
        ];

        foreach ($legs as $leg => $rows) {
            foreach ($rows as $row) {
                $lines[] = self::formatRow($leg, $row, $public);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param Row $row */
    private static function formatRow(string $leg, array $row, bool $public): string
    {
        $scenario = $row['scenario'];
        if ($public && preg_match('/^[a-z0-9][a-z0-9-]*$/D', $scenario) !== 1) {
            $scenario = '(name omitted)';
        }

        $line = sprintf('| %s | %s | %s | %s |', $leg, $scenario, $row['verdict'], $row['ok'] ? 'ok' : 'FAIL');

        return $public ? $line : $line . ' ' . str_replace(['|', "\n"], ['\|', ' '], $row['detail']) . ' |';
    }
}
