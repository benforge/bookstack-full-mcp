<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests;

use NunoMaduro\PhpInsights\Application\Console\Contracts\Formatter;
use NunoMaduro\PhpInsights\Domain\Contracts\HasDetails;
use NunoMaduro\PhpInsights\Domain\Contracts\Insight;
use NunoMaduro\PhpInsights\Domain\Insights\InsightCollection;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/** Keep the counts before PHP Insights discards the second decimal. */
final class BadgeInsights implements Formatter
{
    public function __construct(private readonly OutputInterface $output) {}

    /** @param array<int, string> $metrics */
    public function format(InsightCollection $insightCollection, array $metrics): void
    {
        $results = $insightCollection->results();
        /** @var array<string, list<Insight>> $rules */
        $rules = (new ReflectionProperty($results, 'perCategoryInsights'))->getValue($results);
        $counts = [
            $this->clean($rules['Code']),
            $this->simple($rules['Complexity'], count($insightCollection->getCollector()->getFiles())),
            $this->clean($rules['Architecture']),
            $this->clean($rules['Style']),
        ];
        $scores = [$results->getCodeQuality(), $results->getComplexity(), $results->getStructure(), $results->getStyle()];
        foreach ($counts as $index => [$passed, $total]) {
            if ((float) intdiv(1000 * $passed, $total) / 10 !== $scores[$index]) {
                throw new RuntimeException('Badge counts differ from the PHP Insights scores.');
            }
        }

        $this->output->writeln('Badge counts match all four PHP Insights scores.');
        $file = getenv('BADGE_INSIGHTS');
        if (is_string($file) && file_put_contents($file, json_encode($counts, JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Cannot record PHP Insights counts.');
        }
    }

    /**
     * @param list<Insight> $rules
     * @return array{int, int}
     */
    private function clean(array $rules): array
    {
        return [count(array_filter($rules, static fn (Insight $rule): bool => !$rule->hasIssue())), count($rules)];
    }

    /**
     * @param list<Insight> $rules
     * @return array{int, int}
     */
    private function simple(array $rules, int $files): array
    {
        $total = $files * count($rules);
        $clean = $total;
        foreach ($rules as $rule) {
            if ($rule instanceof HasDetails) {
                $clean -= count($rule->getDetails());
            }
        }

        return [$clean, $total];
    }
}
