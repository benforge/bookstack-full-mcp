<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use PHPUnit\Runner\CodeCoverage;
use RuntimeException;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;

/**
 * Connects Pest mutation testing to the disposable BookStack host of the worker.
 *
 * scripts/check-mutation.sh sets BSFM_MUTATION_REPORTS. Without it, these
 * hooks do nothing, so the normal HTTP suites do not change.
 *
 * - Before each HTTP test, the module of the worker instance gets the source of
 *   the repository, with the mutant of this Pest process if there is one.
 * - Before the first HTTP test of each Pest process, the module tables of the
 *   worker instance get back the tables and rows of the first HTTP test on
 *   this instance. A test that an earlier mutant stopped half way can leave
 *   them broken, and the batches of a route cache mode use the same
 *   instances. The next mutant or batch must not fail because of that.
 * - After each HTTP test of the first run, the host lines of the test go into
 *   the coverage of the test, so the plugin knows which tests cover a mutant.
 */
final class HostMutation
{
    private const string MUTANT_ORIGINAL = 'PEST_MUTATION_TESTING';

    private const string MUTANT_FILE = 'PEST_MUTATION_FILE';

    private static bool $tablesReady = false;

    /**
     * The plugin gives each mutant a time limit of the first run plus 20 %. A
     * mutant that no test kills runs its covering tests in series, so the first
     * run is serial too. pest-plugin-mutate 5.0.2 removes --parallel from its
     * own arguments only, and Pest reads it again from argv when it handles them.
     */
    public static function serialFirstRun(): void
    {
        if (self::reports() === null || getenv(self::MUTANT_ORIGINAL) !== false || !  is_array($_SERVER['argv'] ?? null)) {
            return;
        }

        $_SERVER['argv'] = array_values(array_filter($_SERVER['argv'], static fn (mixed $argument): bool => $argument !== '--parallel'));
    }

    public static function beforeTest(): void
    {
        $reports = self::reports();
        if ($reports === null) {
            return;
        }

        // The coverage of a test holds only the requests of that test: not the
        // setup of the instance, an earlier test or the run of a mutant.
        self::fragments(self::coverageDirectory($reports));
        self::prepareModuleTables();
        $source = self::source();
        $module = Fixtures::get()->instancePath() . '/themes/bsfm-http-tests/modules/bookstack-full-mcp/src';
        foreach (self::sourceFiles($source) as $relative) {
            self::install(self::wanted("$source/$relative"), "$module/$relative");
        }
    }

    public static function afterTest(): void
    {
        $reports = self::reports();
        if ($reports === null || getenv(self::MUTANT_ORIGINAL) !== false) {
            return;
        }

        $lines = [];
        foreach (self::fragments(self::coverageDirectory($reports)) as $fragment) {
            self::addFragment($lines, $fragment);
        }

        $coverage = CodeCoverage::instance();
        if ($lines !== [] && $coverage->isActive()) {
            $coverage->codeCoverage()->append(RawCodeCoverageData::fromLineCoverage($lines));
        }
    }

    /**
     * Saves the module tables at the first HTTP test on the instance. Puts
     * them back at the first HTTP test of each later Pest process: the
     * mutants and the first runs of the next batches.
     */
    private static function prepareModuleTables(): void
    {
        if (self::$tablesReady) {
            return;
        }

        self::$tablesReady = true;
        if (Database::hasSavedModuleTables()) {
            Database::restoreModuleTables();
        } else {
            Database::saveModuleTables();
        }
    }

    private static function reports(): ?string
    {
        $reports = getenv('BSFM_MUTATION_REPORTS');

        return is_string($reports) && $reports !== '' ? $reports : null;
    }

    private static function source(): string
    {
        $source = realpath(dirname(__DIR__, 3) . '/src');
        if ($source === false) {
            throw new RuntimeException('The repository has no src folder.');
        }

        return $source;
    }

    /** @return list<string> */
    private static function sourceFiles(string $source): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen($source) + 1);
            }
        }

        return $files;
    }

    /** The file that the module must contain: the mutant for its original, else the original. */
    private static function wanted(string $original): string
    {
        $mutated = getenv(self::MUTANT_ORIGINAL);
        $file = getenv(self::MUTANT_FILE);

        return $mutated === $original && is_string($file) && $file !== '' ? $file : $original;
    }

    private static function install(string $from, string $to): void
    {
        $content = file_get_contents($from);
        if ($content === false) {
            throw new RuntimeException("Cannot read $from.");
        }

        if (is_file($to) && hash_file('sha256', $to) === hash('sha256', $content)) {
            return;
        }

        // OPcache of the host compares modification times: give each copy a new one.
        $previous = filemtime($to);
        if (file_put_contents($to, $content) !== strlen($content) || !  touch($to, max(time(), (int) $previous + 1))) {
            throw new RuntimeException("Cannot write $to.");
        }

        clearstatcache(true, $to);
    }

    private static function coverageDirectory(string $reports): string
    {
        $mode = getenv('HTTP_TEST_ROUTE_CACHE');
        $worker = getenv('TEST_TOKEN');

        return "$reports/coverage-$mode-$worker";
    }

    /**
     * Waits for the host requests to write their coverage, then takes the
     * coverage fragments out of the folder.
     *
     * @return list<string> The content of each fragment.
     */
    private static function fragments(string $directory): array
    {
        self::waitForRequests($directory);
        $contents = [];
        $fragments = glob("$directory/http-*");
        foreach ($fragments === false ? [] : $fragments as $fragment) {
            $contents[] = (string) file_get_contents($fragment);
            unlink($fragment);
        }

        return $contents;
    }

    private static function waitForRequests(string $directory): void
    {
        for ($attempt = 0; glob("$directory/pending-*") !== []; $attempt++) {
            if ($attempt === 200) {
                throw new RuntimeException('A host request did not write its coverage.');
            }

            usleep(10_000);
        }
    }

    /** @param array<non-empty-string, array<int<1, max>, int>> $lines */
    private static function addFragment(array &$lines, string $fragment): void
    {
        $data = json_decode($fragment, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid host coverage fragment.');
        }

        $source = self::source();
        foreach ($data as $relative => $result) {
            $hits = is_array($result) && is_array($result['lines'] ?? null) ? $result['lines'] : [];
            foreach ($hits as $line) {
                if (is_int($line) && $line > 0) {
                    $lines["$source/$relative"][$line] = 1;
                }
            }
        }
    }
}
