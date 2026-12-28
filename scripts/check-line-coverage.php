<?php

declare(strict_types=1);

use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\StaticAnalysis\ParsingSourceAnalyser;

require dirname(__DIR__) . '/vendor/autoload.php';

const REFERENCE_COVERED_LINES = 1198;
const REFERENCE_EXECUTABLE_LINES = 1293;

/**
 * @return array<string, array<int, bool>> Executable lines and their unit hits.
 */
function unitLines(string $path, string $source): array
{
    if (! is_file($path)) {
        throw new RuntimeException('Missing unit coverage report.');
    }

    $report = simplexml_load_file($path, options: LIBXML_NONET);
    if ($report === false || $report->getName() !== 'coverage') {
        throw new RuntimeException('Invalid unit coverage report.');
    }

    $lines = [];
    $files = $report->xpath('//project//file');
    foreach (is_array($files) ? $files : [] as $file) {
        $filename = realpath((string) $file['name']);
        if ($filename === false || ! str_starts_with($filename, $source . '/')) {
            throw new RuntimeException('Unit coverage references a file outside the source directory.');
        }

        $lines[substr($filename, strlen($source) + 1)] = statementLines($file);
    }

    requireUnitFiles($lines, $source);

    return $lines;
}

/** @return array<int, bool> */
function statementLines(SimpleXMLElement $file): array
{
    $lines = [];
    foreach ($file->line as $line) {
        if ((string) $line['type'] === 'stmt') {
            $lines[(int) $line['num']] = (int) $line['count'] > 0;
        }
    }

    return $lines;
}

/** @param array<string, array<int, bool>> $lines */
function requireUnitFiles(array $lines, string $source): void
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($source) + 1);
        if (! array_key_exists($relative, $lines)) {
            throw new RuntimeException("Missing executable lines for $relative.");
        }
    }
}

/** @return Generator<array-key, mixed> */
function httpEntries(string $reports): Generator
{
    foreach ([0, 1] as $mode) {
        $files = glob("$reports/http-$mode/http-*");
        if ($files === false || $files === []) {
            throw new RuntimeException("Missing HTTP coverage for route cache mode $mode.");
        }

        foreach ($files as $file) {
            yield from httpFragment($file, $mode);
        }
    }
}

/** @param array<string, array<int, bool>> $lines */
function unionHttpLines(array &$lines, string $reports, string $source): void
{
    $hashes = [];
    $hits = [];
    foreach (httpEntries($reports) as $relative => $result) {
        if (! is_string($relative) || ! array_key_exists($relative, $lines)) {
            throw new RuntimeException('Invalid HTTP coverage file entry.');
        }

        $hashes[$relative] ??= hash_file('sha256', "$source/$relative");
        $hits[$relative] ??= [];
        addHttpHits($hits[$relative], $relative, $hashes[$relative], $result);
    }

    foreach ($hits as $relative => $fileHits) {
        if ($fileHits !== []) {
            markCoveredLines($lines[$relative], "$source/$relative", $fileHits);
        }
    }
}

/**
 * @param array<int, bool> $lines
 * @param array<positive-int, int> $hits
 * @param non-empty-string $path
 */
function markCoveredLines(array &$lines, string $path, array $hits): void
{
    $code = file_get_contents($path);
    if ($code === false) {
        throw new RuntimeException("Cannot read $path.");
    }

    $analysis = (new ParsingSourceAnalyser())->analyse($path, $code, true, false);
    if (! $analysis->wasParsed()) {
        throw new RuntimeException("Cannot parse $path.");
    }

    // Only unit.xml defines which lines count towards the total.
    $coverage = RawCodeCoverageData::fromLineCoverage([$path => $hits]);
    $coverage->markExecutableLineByBranch($path, $analysis->executableLines());
    foreach ($coverage->lineCoverage()[$path] as $number => $count) {
        if ($count > 0 && isset($lines[$number])) {
            $lines[$number] = true;
        }
    }
}

/** @return non-empty-array<array-key, mixed> */
function httpFragment(string $file, int $mode): array
{
    $data = file_get_contents($file);
    $hits = $data === false ? null : json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($hits) || $hits === []) {
        throw new RuntimeException("Invalid HTTP coverage fragment for route cache mode $mode.");
    }

    return $hits;
}

/** @param array<positive-int, int> $hits */
function addHttpHits(array &$hits, string $relative, string|false $hash, mixed $result): void
{
    if (! is_array($result) || ! is_array($result['lines'] ?? null)) {
        throw new RuntimeException('Invalid HTTP coverage file entry.');
    }

    if ($hash === false || $hash !== ($result['sha256'] ?? null)) {
        throw new RuntimeException("HTTP coverage source differs: $relative");
    }

    foreach ($result['lines'] as $number) {
        if (! is_int($number) || $number < 1) {
            throw new RuntimeException("Invalid HTTP line number for $relative.");
        }

        $hits[$number] = 1;
    }
}

/** @param list<int> $numbers */
function lineRanges(array $numbers): string
{
    sort($numbers, SORT_NUMERIC);
    $ranges = [];
    $start = null;
    foreach ($numbers as $index => $number) {
        $start ??= $number;
        if (($numbers[$index + 1] ?? null) === $number + 1) {
            continue;
        }

        $ranges[] = $start === $number ? (string) $start : "$start-$number";
        $start = null;
    }

    return implode(', ', $ranges);
}

/** @param array<string, array<int, bool>> $lines */
function printUncoveredLines(array $lines): void
{
    ksort($lines, SORT_STRING);
    foreach ($lines as $path => $file) {
        $missing = array_keys($file, false, true);
        if ($missing !== []) {
            printf("Uncovered: %s: %s\n", $path, lineRanges($missing));
        }
    }
}

/**
 * Tells whether the coverage must reach the reference. COVERAGE_REFERENCE is
 * measure by default, or enforce.
 */
function enforcesReference(): bool
{
    return match (getenv('COVERAGE_REFERENCE')) {
        false, '', 'measure' => false,
        'enforce' => true,
        default => throw new RuntimeException('Set COVERAGE_REFERENCE to measure or enforce.'),
    };
}

$reports = $argv[1] ?? '';
$source = realpath($argv[2] ?? dirname(__DIR__) . '/src');

try {
    $enforce = enforcesReference();
    if (! is_dir($reports) || $source === false || ! is_dir($source)) {
        throw new RuntimeException('A coverage report directory and a source directory are required.');
    }

    $lines = unitLines("$reports/unit.xml", $source);
    unionHttpLines($lines, $reports, $source);

    $covered = array_sum(array_map(static fn (array $file): int => count(array_filter($file)), $lines));
    $executable = array_sum(array_map(count(...), $lines));
    if ($executable === 0) {
        throw new RuntimeException('The unit report contains no executable lines.');
    }

    printf("%d / %d executable lines covered (%.8f%%).\n", $covered, $executable, 100 * $covered / $executable);
    printUncoveredLines($lines);
    if ($covered * REFERENCE_EXECUTABLE_LINES < $executable * REFERENCE_COVERED_LINES) {
        $below = sprintf('Coverage is below %d / %d.', REFERENCE_COVERED_LINES, REFERENCE_EXECUTABLE_LINES);
        if ($enforce) {
            fwrite(STDERR, $below . "\n");
            exit(1);
        }

        printf("%s Set COVERAGE_REFERENCE=enforce to make this check fail.\n", $below);
    }
} catch (RuntimeException | JsonException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(2);
}
