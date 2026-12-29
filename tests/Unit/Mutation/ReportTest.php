<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\BenchError;
use BookStackFullMcp\Tests\Mutation\Control;
use BookStackFullMcp\Tests\Mutation\Plan;
use BookStackFullMcp\Tests\Mutation\Report;

/*
 * scripts/check-mutation.sh gives the report of each batch and the records of
 * its mutant processes to scripts/check-mutation-report.php. These tests use
 * the summary lines that pest-plugin-mutate prints with --colors=never. A
 * record is the file that scripts/coverage-php.sh writes for a mutant process:
 * "<exit code>, <mutated file>, <TEST_TOKEN>" with tabs, and next to it the
 * JUnit log of the process.
 */

function mutationReport(string $mutations, int $processes = 2): string
{
    return implode(PHP_EOL, [
        '  Mutating application files...',
        '  9 Mutations for 1 Files created',
        '',
        "  Mutations: {$mutations}",
        '  Score:     66.67%',
        '  Duration:  20.42s',
        "  Parallel:  {$processes} processes",
        '',
    ]);
}

/**
 * The JUnit log that Pest writes for one failed test. The text of the element
 * is the test name, "<class>: <message>" and one "at <file>:<line>" line for
 * each frame, the place of the throw first.
 */
function mutationJournal(string $type, string $origin, string $test = 'tests/Http/RightsTest.php::it checks the rights'): string
{
    $element = str_ends_with($type, 'ExpectationFailedException') ? 'failure' : 'error';

    return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites>
          <testsuite name="Tests\\Http\\RightsTest" file="tests/Http/RightsTest.php" tests="1" assertions="0" errors="1" failures="0" skipped="0" time="0.1">
            <testcase name="it checks the rights" file="{$test}" class="Tests\\Http\\RightsTest" classname="Tests.Http.RightsTest" assertions="0" time="0.1">
              <{$element} type="{$type}">it checks the rights{$type}: The message
        at {$origin}
        at tests/Http/RightsTest.php:12</{$element}>
            </testcase>
          </testsuite>
        </testsuites>
        XML;
}

/**
 * @param list<array{status: int, journal: ?string, file?: string, token?: string}> $records
 */
function mutationRecords(array $records): string
{
    $directory = sys_get_temp_dir() . '/bsfm-records-' . bin2hex(random_bytes(6));
    mkdir($directory);
    register_shutdown_function(static function () use ($directory): void {
        $files = glob("{$directory}/*");
        array_map(unlink(...), $files === false ? [] : $files);
        rmdir($directory);
    });
    foreach ($records as $index => $record) {
        $fields = [$record['status'], $record['file'] ?? dirname(__DIR__, 3) . '/src/OAuth/Token.php', $record['token'] ?? '1'];
        file_put_contents("{$directory}/{$index}.record", implode("\t", $fields) . "\n");
        if ($record['journal'] !== null) {
            file_put_contents("{$directory}/{$index}.xml", $record['journal']);
        }
    }

    return $directory;
}

/** Records of the mutants that tests killed and of the mutants that escaped. */
function mutationRecordsOf(int $escaped, int $killed, string $kill = ''): string
{
    $kill = $kill === '' ? mutationJournal(\PHPUnit\Framework\ExpectationFailedException::class, 'tests/Http/RightsTest.php:15') : $kill;

    return mutationRecords([
        ...array_fill(0, $escaped, ['status' => 0, 'journal' => null]),
        ...array_fill(0, $killed, ['status' => 1, 'journal' => $kill]),
    ]);
}

/**
 * The "file" stream wrapper of PHP with a hook: it calls a function before each
 * read of a file. A test uses it to change a file between two reads of it,
 * without a named pipe or a second process.
 */
final class ReadHook
{
    /** @var resource|null */
    public $context;

    /** @var resource */
    private $handle;

    private static ?Closure $before = null;

    /**
     * @param Closure(string): void $before Called with the path of each file that is opened for reading.
     * @param Closure(): mixed $run
     */
    public static function around(Closure $before, Closure $run): mixed
    {
        self::$before = $before;
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);

        try {
            return $run();
        } finally {
            stream_wrapper_restore('file');
            self::$before = null;
        }
    }

    private static function real(Closure $call): mixed
    {
        stream_wrapper_restore('file');

        try {
            return $call();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }

    public function stream_open(string $path, string $mode): bool
    {
        if (str_starts_with($mode, 'r') && self::$before !== null) {
            $before = self::$before;
            self::real(static fn () => $before($path));
        }

        $handle = self::real(static fn () => fopen($path, $mode));
        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_write(string $data): int|false
    {
        return fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        return self::real(static fn () => is_file($path) ? stat($path) : false);
    }
}

it('accepts a complete report', function (): void {
    expect((new Report(mutationReport('3 untested, 6 tested'), mutationRecordsOf(3, 6)))->problems('oauth-schema', 2, 66.66))->toBe([]);
});

it('saves the killed mutants of an accepted report as the obligations of the control run', function (): void {
    $records = mutationRecordsOf(1, 2);

    expect((new Report(mutationReport('1 untested, 2 tested'), $records))->problems('oauth-schema', 2, 66.66))->toBe([])
        ->and(Plan::load($records)->kills ?? [])->toHaveCount(2);
});

it('plans the killing tests that it validated, also when a record changes after the validation', function (): void {
    $journal = mutationJournal(\PHPUnit\Framework\ExpectationFailedException::class, 'tests/Http/RightsTest.php:15');
    $changed = str_replace('it checks the rights', 'it checks another right', $journal);
    // Load the classes of the check before the hook, so that it sees only the reads of the records.
    (new Report(mutationReport('1 tested'), mutationRecords([['status' => 1, 'journal' => $journal]])))->problems('example', 2, 100.0);
    $records = mutationRecords([['status' => 1, 'journal' => $journal]]);
    $opens = 0;

    // A second read of the log is the first change that a report check cannot see.
    $problems = ReadHook::around(
        static function (string $path) use ($records, $changed, &$opens): void {
            if ($path === "{$records}/0.xml" && ++$opens === 2) {
                file_put_contents($path, $changed);
            }
        },
        static fn (): array => (new Report(mutationReport('1 tested'), $records))->problems('example', 2, 100.0),
    );
    file_put_contents("{$records}/0.xml", $changed);
    $final = (new Control($records, dirname(__DIR__, 3)))->problems('example', Plan::digest($records));

    expect($problems)->toBe([])
        ->and(Plan::load($records)->kills[0]->test ?? null)->toBe('Tests\Http\RightsTest::it checks the rights')
        ->and(implode("\n", $final))->toContain('changed since the plan of the control run (failed test Tests\Http\RightsTest::it checks the rights, now Tests\Http\RightsTest::it checks another right)');
});

it('saves no obligation for a refused report', function (): void {
    $records = mutationRecordsOf(1, 2);

    expect((new Report(mutationReport('1 untested, 2 tested'), $records))->problems('oauth-schema', 2, 100.0))->not->toBe([])
        ->and(Plan::load($records))->toBeNull();
});

it('compares the truncated score with the batch minimum', function (float $minimum, string $problem): void {
    // Pest displays 66.67% for six tested mutants out of nine.
    $report = new Report(mutationReport('1 untested, 2 uncovered, 6 tested'), mutationRecordsOf(1, 6));

    expect($report->problems('example', 2, $minimum))->toBe([$problem]);
})->with([
    'one hundredth above' => [66.65, 'Batch example scored 66.66%. Raise min from 66.65 to 66.66 in tests/Mutation/batches.json.'],
    'one hundredth below' => [66.67, 'Batch example scored 66.66% below the minimum of 66.67%.'],
]);

it('accepts an exact minimum without losing a hundredth', function (): void {
    // A float ratio gives 56.99 for 57 tested mutants out of 100.
    expect((new Report(mutationReport('43 untested, 57 tested'), mutationRecordsOf(43, 57)))->problems('example', 2, 57.0))->toBe([]);
});

it('refuses unreliable mutant counts', function (string $counts): void {
    expect((new Report(mutationReport($counts), mutationRecordsOf(0, 0)))->problems('example', 2, 100.0))
        ->toBe(['Invalid mutation counts for batch example.']);
})->with(['0 tested', '3 unknown, 6 tested', '3 pending, 6 tested']);

it('refuses a report without its summary', function (string $log): void {
    expect((new Report($log, mutationRecordsOf(0, 0)))->problems('oauth-schema', 2, 66.66))
        ->toBe(['The mutation report of batch oauth-schema is missing.']);
})->with([
    'empty log' => '',
    'no mutations line' => str_replace('  Mutations: ', '  Mutation: ', mutationReport('6 tested')),
    'no score line' => str_replace('  Score: ', '  Scores: ', mutationReport('6 tested')),
    'other process count' => mutationReport('6 tested', 1),
]);

it('refuses a batch with a timed-out mutant', function (string $mutations, string $problem): void {
    expect((new Report(mutationReport($mutations), mutationRecordsOf(0, 0)))->problems('oauth-schema', 2, 66.66))->toBe([$problem]);
})->with([
    'probe of a sleep' => ['3 uncovered, 4 timeout, 2 tested', 'Mutants that timed out in batch oauth-schema: 4.'],
    'one timeout' => ['1 untested, 1 timeout, 7 tested', 'Mutants that timed out in batch oauth-schema: 1.'],
]);

it('checks the report file of a batch', function (string $log, string $records, int $status, string $output): void {
    $file = tempnam(sys_get_temp_dir(), 'bsfm-report-');
    file_put_contents($file, $log);
    $command = sprintf('%s scripts/check-mutation-report.php oauth-schema 2 %s 66.66 %s', PHP_BINARY, escapeshellarg($file), escapeshellarg($records));
    exec($command . ' 2>&1', $lines, $code);
    unlink($file);

    expect($code)->toBe($status)
        ->and(implode(PHP_EOL, $lines))->toBe($output);
})->with([
    'complete' => [mutationReport('3 untested, 6 tested'), mutationRecordsOf(3, 6), 0, ''],
    'raise' => [mutationReport('9 tested'), mutationRecordsOf(0, 9), 1, 'Batch oauth-schema scored 100.00%. Raise min from 66.66 to 100.00 in tests/Mutation/batches.json.'],
    'below' => [mutationReport('4 uncovered, 5 tested'), mutationRecordsOf(0, 5), 1, 'Batch oauth-schema scored 55.55% below the minimum of 66.66%.'],
    'missing' => ['', mutationRecordsOf(0, 0), 1, 'The mutation report of batch oauth-schema is missing.'],
    'timeout' => [mutationReport('3 uncovered, 4 timeout, 2 tested'), mutationRecordsOf(0, 2), 1, 'Mutants that timed out in batch oauth-schema: 4.'],
    'killed by the bench' => [
        mutationReport('9 tested'),
        mutationRecords(array_fill(0, 9, ['status' => 1, 'journal' => mutationJournal(BenchError::class, 'tests/Http/Support/Fixtures.php:31')])),
        1,
        'Batch oauth-schema: 9 mutants were killed by a test bench error, not by a test. The first of them failed test tests/Http/RightsTest.php::it checks the rights with ' . BenchError::class . ' at tests/Http/Support/Fixtures.php:31.',
    ],
]);

it('refuses a mutant that a test bench error killed', function (): void {
    $records = mutationRecords([
        ...array_fill(0, 100, ['status' => 1, 'journal' => mutationJournal(\PHPUnit\Framework\ExpectationFailedException::class, 'tests/Http/RightsTest.php:15')]),
        ['status' => 2, 'journal' => mutationJournal(BenchError::class, 'tests/Http/Support/Fixtures.php:31'), 'file' => dirname(__DIR__, 3) . '/src/Auth/Authenticate.php', 'token' => '3'],
    ]);

    expect((new Report(mutationReport('101 tested'), $records))->problems('rights-authenticate', 2, 100.0))->toBe([
        'Batch rights-authenticate: 1 mutant was killed by a test bench error, not by a test. The first of them failed test tests/Http/RightsTest.php::it checks the rights with ' . BenchError::class . ' at tests/Http/Support/Fixtures.php:31.',
    ]);
});

it('groups the mutants that a bench error killed at the same origin in one message', function (): void {
    $bench = static fn (string $origin, string $file, string $token): array => [
        'status' => 1,
        'journal' => mutationJournal(BenchError::class, $origin),
        'file' => dirname(__DIR__, 3) . $file,
        'token' => $token,
    ];
    $records = mutationRecords([
        $bench('tests/Http/Support/Fixtures.php:31', '/src/Auth/Authenticate.php', '1'),
        $bench('tests/Http/Support/Fixtures.php:31', '/src/OAuth/Token.php', '2'),
        $bench('tests/Http/Support/Fixtures.php:31', '/src/OAuth/Token.php', '1'),
        $bench('tests/Http/Support/Http.php:111', '/src/OAuth/Token.php', '2'),
    ]);

    expect((new Report(mutationReport('4 tested'), $records))->problems('rights-authenticate', 2, 100.0))->toBe([
        'Batch rights-authenticate: 3 mutants were killed by a test bench error, not by a test. The first of them failed test tests/Http/RightsTest.php::it checks the rights with ' . BenchError::class . ' at tests/Http/Support/Fixtures.php:31.',
        'Batch rights-authenticate: 1 mutant was killed by a test bench error, not by a test. The first of them failed test tests/Http/RightsTest.php::it checks the rights with ' . BenchError::class . ' at tests/Http/Support/Http.php:111.',
    ]);
});

it('refuses a report that has other counts than its records', function (int $escaped, int $killed, string $mutations, string $problem): void {
    expect((new Report(mutationReport($mutations), mutationRecordsOf($escaped, $killed)))->problems('rights-authenticate', 2, 100.0))->toBe([$problem]);
})->with([
    'one record less than the tested mutants' => [0, 100, '101 tested', 'Batch rights-authenticate: the report counts 101 tested mutants, but 100 processes exited with a non-zero code.'],
    'one record more than the tested mutants' => [0, 102, '101 tested', 'Batch rights-authenticate: the report counts 101 tested mutants, but 102 processes exited with a non-zero code.'],
    'no record at all' => [0, 0, '101 tested', 'Batch rights-authenticate: the report counts 101 tested mutants, but 0 processes exited with a non-zero code.'],
    'one escape less than the untested mutants' => [2, 6, '3 untested, 6 tested', 'Batch rights-authenticate: the report counts 3 untested mutants, but 2 processes exited with code 0.'],
    'one escape more than the untested mutants' => [4, 6, '3 untested, 6 tested', 'Batch rights-authenticate: the report counts 3 untested mutants, but 4 processes exited with code 0.'],
    'an escape without untested mutants' => [1, 6, '6 tested', 'Batch rights-authenticate: the report counts 0 untested mutants, but 1 processes exited with code 0.'],
]);

it('refuses a mutant that exited with a code but did not fail a test', function (?string $journal, string $cause): void {
    $records = mutationRecords([
        ['status' => 1, 'journal' => mutationJournal(\PHPUnit\Framework\ExpectationFailedException::class, 'tests/Http/RightsTest.php:15')],
        ['status' => 2, 'journal' => $journal, 'token' => '2'],
    ]);

    expect((new Report(mutationReport('2 tested'), $records))->problems('example', 2, 100.0))
        ->toBe(["Batch example: the mutant of src/OAuth/Token.php exited with code 2 in slot 2 and {$cause}"]);
})->with([
    'no JUnit log' => [null, 'has no JUnit log.'],
    'an empty JUnit log' => ['', 'has a JUnit log with no failed test.'],
    'a log that is not XML' => ['PHP Fatal error: Out of memory', 'has a JUnit log with no failed test.'],
    'a log with only passed tests' => [
        '<?xml version="1.0"?><testsuites><testsuite name="a" tests="1"><testcase name="it passes" file="tests/Http/RightsTest.php::it passes"/></testsuite></testsuites>',
        'has a JUnit log with no failed test.',
    ],
    'a log whose only error belongs to the test suite' => [
        '<?xml version="1.0"?><testsuites><testsuite name="a" tests="1"><error type="RuntimeException">setup failed</error></testsuite></testsuites>',
        'has a JUnit log with no failed test.',
    ],
    'a log with only a skipped test' => [
        '<?xml version="1.0"?><testsuites><testsuite name="a" tests="1"><testcase name="it skips"><skipped/></testcase></testsuite></testsuites>',
        'has a JUnit log with no failed test.',
    ],
]);

it('refuses a record that it cannot read', function (string $content): void {
    $records = mutationRecordsOf(0, 1);
    file_put_contents($records . '/broken.record', $content);

    expect((new Report(mutationReport('1 tested'), $records))->problems('example', 2, 100.0))
        ->toBe(['Batch example: the mutation record broken.record is unreadable.']);
})->with(['empty' => '', 'no exit code' => "x\tsrc/OAuth/Token.php\t1\n", 'no mutated file' => "1\t\t1\n", 'no slot' => "1\tsrc/OAuth/Token.php\n"]);

it('accepts the mutants that a test killed, whatever the exception', function (string $type, string $origin): void {
    $records = mutationRecords(array_fill(0, 3, ['status' => 2, 'journal' => mutationJournal($type, $origin)]));

    expect((new Report(mutationReport('3 tested'), $records))->problems('rights-authenticate', 2, 100.0))->toBe([]);
})->with([
    'an invalid expectation in a test file' => [\Pest\Exceptions\InvalidExpectationValue::class, 'tests/Http/DiscoveryTest.php:52'],
    'a failed expectation' => [\PHPUnit\Framework\ExpectationFailedException::class, 'tests/Http/McpProfilesTest.php:139'],
    'a data error of the response reader' => ['RuntimeException', 'tests/Http/Support/Json.php:53'],
    'an error of the module' => ['TypeError', 'tests/Http/Support/Mcp.php:80'],
]);

it('names the first failed test of the log', function (): void {
    $journal = <<<'XML'
        <?xml version="1.0"?>
        <testsuites><testsuite name="a" tests="2">
          <testcase name="it passes" file="tests/Http/A.php::it passes"/>
          <testcase name="it fails" file="tests/Http/B.php::it fails"><failure type="PHPUnit\Framework\ExpectationFailedException">it fails
        at tests/Http/B.php:9</failure></testcase>
          <testcase name="it also fails" file="tests/Http/C.php::it also fails"><error type="BookStackFullMcp\Tests\Http\Support\BenchError">it also fails
        at tests/Http/Support/Fixtures.php:31</error></testcase>
        </testsuite></testsuites>
        XML;
    $records = mutationRecords([['status' => 1, 'journal' => $journal]]);

    expect((new Report(mutationReport('1 tested'), $records))->problems('example', 2, 100.0))->toBe([]);
});
