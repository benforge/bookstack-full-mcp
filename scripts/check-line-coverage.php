<?php

declare(strict_types=1);

const REFERENCE_COVERED_LINES = 1120;
const REFERENCE_EXECUTABLE_LINES = 1212;

/**
 * @return array<string, array<int, bool>> Executable lines and their unit hits.
 */
function unitLines(string $path, string $source): array
{
    if (!is_file($path)) {
        throw new RuntimeException('Missing unit coverage report.');
    }

    $report = simplexml_load_file($path, options: LIBXML_NONET);
    if ($report === false || $report->getName() !== 'coverage') {
        throw new RuntimeException('Invalid unit coverage report.');
    }

    $lines = [];
    foreach ($report->xpath('//project//file') ?: [] as $file) {
        $filename = realpath((string) $file['name']);
        if ($filename === false || !str_starts_with($filename, $source . '/')) {
            throw new RuntimeException('Unit coverage references a file outside the source directory.');
        }

        $relative = substr($filename, strlen($source) + 1);
        $lines[$relative] = [];
        foreach ($file->line as $line) {
            if ((string) $line['type'] === 'stmt') {
                $lines[$relative][(int) $line['num']] = (int) $line['count'] > 0;
            }
        }
    }

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $relative = substr($file->getPathname(), strlen($source) + 1);
        if ($file->isFile() && $file->getExtension() === 'php' && !array_key_exists($relative, $lines)) {
            throw new RuntimeException("Missing executable lines for $relative.");
        }
    }

    return $lines;
}

/**
 * @param array<string, array<int, bool>> $lines
 */
function unionHttpLines(array &$lines, string $reports, string $source, int $mode): void
{
    $files = glob("$reports/http-$mode/http-*");
    if ($files === false || $files === []) {
        throw new RuntimeException("Missing HTTP coverage for route cache mode $mode.");
    }

    $hashes = [];
    foreach ($files as $file) {
        $data = file_get_contents($file);
        $hits = $data === false ? null : json_decode($data, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($hits) || $hits === []) {
            throw new RuntimeException("Invalid HTTP coverage fragment for route cache mode $mode.");
        }

        foreach ($hits as $relative => $result) {
            if (!array_key_exists($relative, $lines) || !is_array($result) || !is_array($result['lines'] ?? null)) {
                throw new RuntimeException('Invalid HTTP coverage file entry.');
            }

            $hashes[$relative] ??= hash_file('sha256', "$source/$relative");
            if ($hashes[$relative] === false || $hashes[$relative] !== ($result['sha256'] ?? null)) {
                throw new RuntimeException("HTTP coverage source differs: $relative");
            }

            foreach ($result['lines'] as $number) {
                if (!is_int($number) || $number < 1) {
                    throw new RuntimeException("Invalid HTTP line number for $relative.");
                }

                if (array_key_exists($number, $lines[$relative])) {
                    $lines[$relative][$number] = true;
                }
            }
        }
    }
}

$reports = $argv[1] ?? '';
$source = realpath($argv[2] ?? dirname(__DIR__) . '/src');

try {
    if (!is_dir($reports) || $source === false || !is_dir($source)) {
        throw new RuntimeException('A coverage report directory and a source directory are required.');
    }

    $lines = unitLines("$reports/unit.xml", $source);
    unionHttpLines($lines, $reports, $source, 0);
    unionHttpLines($lines, $reports, $source, 1);

    $covered = array_sum(array_map(static fn (array $file): int => count(array_filter($file)), $lines));
    $executable = array_sum(array_map(count(...), $lines));
    if ($executable === 0) {
        throw new RuntimeException('The unit report contains no executable lines.');
    }

    printf("%d / %d executable lines covered (%.8f%%).\n", $covered, $executable, 100 * $covered / $executable);
    if ($covered * REFERENCE_EXECUTABLE_LINES < $executable * REFERENCE_COVERED_LINES) {
        fwrite(STDERR, sprintf("Coverage is below %d / %d.\n", REFERENCE_COVERED_LINES, REFERENCE_EXECUTABLE_LINES));
        exit(1);
    }
} catch (RuntimeException | JsonException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(2);
}
