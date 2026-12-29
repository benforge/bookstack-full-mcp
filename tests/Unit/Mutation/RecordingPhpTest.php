<?php

declare(strict_types=1);

/*
 * scripts/check-mutation.sh puts scripts/coverage-php.sh first in the PATH as
 * php. It records the Pest process of a mutant, and no other PHP process.
 */

/** The source of a stand-in for vendor/bin/pest. */
function fakePest(): string
{
    return <<<'PHP'
        #!/usr/bin/env php
        <?php
        // Stand-in for vendor/bin/pest: write the JUnit log that --log-junit names, then exit with the given code.
        $arguments = array_slice($argv, 1);
        $position = array_search('--log-junit', $arguments, true);
        if ($position !== false) {
            file_put_contents($arguments[$position + 1], '<testsuites/>');
        }
        if (in_array('--wait', $arguments, true)) {
            sleep(30);
        }
        exit((int) getenv('FAKE_EXIT'));
        PHP;
}

/** @return list<string> */
function recordingFiles(string $pattern): array
{
    $files = glob($pattern);

    return $files === false ? [] : $files;
}

/** A folder with the wrapper as php, a stand-in for Pest and a PHP script for a command of a test. */
function recordingBench(): string
{
    $work = sys_get_temp_dir() . '/bsfm-recording-' . bin2hex(random_bytes(6));
    mkdir("{$work}/bin", 0700, true);
    mkdir("{$work}/vendor/bin", 0700, true);
    mkdir("{$work}/records");
    symlink(dirname(__DIR__, 3) . '/scripts/coverage-php.sh', "{$work}/bin/php");
    file_put_contents("{$work}/collector.php", '<?php');
    file_put_contents("{$work}/vendor/bin/pest", fakePest());
    chmod("{$work}/vendor/bin/pest", 0700);
    file_put_contents("{$work}/artisan", "<?php exit((int) getenv('FAKE_EXIT'));");

    return $work;
}

function removeRecordingBench(string $work): void
{
    foreach (['bin/php', 'collector.php', 'vendor/bin/pest', 'artisan'] as $file) {
        unlink("{$work}/{$file}");
    }

    array_map(unlink(...), recordingFiles("{$work}/records/*"));
    array_map(rmdir(...), ["{$work}/bin", "{$work}/vendor/bin", "{$work}/vendor", "{$work}/records", $work]);
}

/**
 * The environment of a PHP process of the bench. The plugin gives a mutant process the file that it
 * mutates, and scripts/check-mutation.sh gives the folder of the records. The PATH starts with the wrapper.
 *
 * @return array<string, string>
 */
function recordingEnvironment(string $work, bool $mutant, bool $folder, string $exit = '2'): array
{
    return [
        'PATH' => "{$work}/bin:" . getenv('PATH'),
        'BSFM_COVERAGE_PHP' => PHP_BINARY,
        'BSFM_COVERAGE_COLLECTOR' => "{$work}/collector.php",
        'HTTP_TEST_WORK' => $work,
        'FAKE_EXIT' => $exit,
        ...($mutant ? ['PEST_MUTATION_TESTING' => '/repository/src/OAuth/Token.php', 'TEST_TOKEN' => '3'] : []),
        ...($folder ? ['BSFM_MUTATION_RECORDS' => "{$work}/records"] : []),
    ];
}

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 *
 * @return array{int, list<string>} The exit code and the names of the files in the folder of the records.
 */
function runRecordedCommand(string $work, array $command, array $environment): array
{
    array_map(unlink(...), recordingFiles("{$work}/records/*"));
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, $environment);
    assert(is_resource($process));
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);

    return [proc_close($process), array_map(basename(...), recordingFiles("{$work}/records/*"))];
}

it('records the exit code, the mutated file, the location and the JUnit log of the Pest process of a mutant', function (string $exit): void {
    $work = recordingBench();

    try {
        [$code, $names] = runRecordedCommand($work, ['vendor/bin/pest', '--bail', '--filter=a|b'], recordingEnvironment($work, true, true, $exit));
        $records = recordingFiles("{$work}/records/*.record");
        $content = $records === [] ? '' : (string) file_get_contents($records[0]);
        $journal = $records === [] ? '' : (string) file_get_contents(substr($records[0], 0, -strlen('.record')) . '.xml');
    } finally {
        removeRecordingBench($work);
    }

    expect($code)->toBe((int) $exit)
        ->and($names)->toHaveCount(2)
        ->and($content)->toBe("{$exit}\t/repository/src/OAuth/Token.php\t3\n")
        ->and($journal)->toBe('<testsuites/>');
})->with(['a mutant that a test killed' => '2', 'a mutant that escaped' => '0']);

// The commands name the wrapper by its path: proc_open() looks for a bare php in the PATH of this process.
it('records no PHP command that a test starts in the mutant process', function (string ...$arguments): void {
    $work = recordingBench();

    try {
        $command = ["{$work}/bin/php", ...array_values(str_replace('<work>', $work, $arguments))];
        $result = runRecordedCommand($work, $command, recordingEnvironment($work, true, true));
    } finally {
        removeRecordingBench($work);
    }

    expect($result)->toBe([2, []]);
})->with([
    'php artisan' => ['artisan'],
    'php with the path of the script' => ['<work>/artisan'],
    'php with a code argument' => ['-r', "exit((int) getenv('FAKE_EXIT'));"],
]);

it('records no Pest process outside a mutant, or without a folder for the records', function (bool $mutant, bool $folder): void {
    $work = recordingBench();

    try {
        $result = runRecordedCommand($work, ['vendor/bin/pest'], recordingEnvironment($work, $mutant, $folder));
    } finally {
        removeRecordingBench($work);
    }

    expect($result)->toBe([2, []]);
})->with([
    'the first run, without a mutant' => [false, true],
    'no folder for the records' => [true, false],
]);

/**
 * Start the Pest process of a mutant that waits, send it SIGTERM when its record exists, and give its
 * exit code and the content of its record.
 *
 * @return array{int, string}
 */
function terminatedPestProcess(string $work): array
{
    $process = proc_open(['vendor/bin/pest', '--wait'], [], $pipes, $work, recordingEnvironment($work, true, true));
    assert(is_resource($process));
    // The wrapper creates its record before it starts PHP.
    $attempt = 0;
    while ($attempt < 100 && recordingFiles("{$work}/records/*.record") === []) {
        usleep(50_000);
        ++$attempt;
    }

    usleep(500_000);
    proc_terminate($process, SIGTERM);
    $code = -1;
    for ($attempt = 0; $attempt < 200 && $code === -1; $attempt++) {
        $status = proc_get_status($process);
        $code = $status['running'] ? -1 : $status['exitcode'];
        usleep($code === -1 ? 50_000 : 0);
    }

    proc_terminate($process, SIGKILL);
    proc_close($process);
    $records = recordingFiles("{$work}/records/*.record");

    return [$code, $records === [] ? '' : (string) file_get_contents($records[0])];
}

it('stops Pest when it gets a signal, as when the plugin ends a mutant that timed out', function (): void {
    $work = recordingBench();

    try {
        [$code, $content] = terminatedPestProcess($work);
    } finally {
        removeRecordingBench($work);
    }

    expect($code)->toBe(143)
        ->and($content)->toBe("143\t/repository/src/OAuth/Token.php\t3\n");
});
