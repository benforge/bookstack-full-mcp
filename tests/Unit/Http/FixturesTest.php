<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;

/*
 * scripts/run-parallel.sh and scripts/check-mutation.sh start one BookStack
 * instance for each Pest worker token from 1 to HTTP_TEST_PROCESSES, and
 * link its fixtures to <token>.json in HTTP_TEST_FIXTURES_DIR.
 * pest-plugin-mutate 5.0.2 gives each mutant process a token from 1 to the
 * number of CPUs. Each process must use the instance of its own token.
 */

/**
 * A folder with the fixture files of four workers. Each file names its own instance.
 */
function workerFixturesFolder(): string
{
    $folder = sys_get_temp_dir() . '/bsfm-fixtures-' . bin2hex(random_bytes(8));
    mkdir($folder, 0700);
    foreach (range(1, 4) as $token) {
        file_put_contents("{$folder}/{$token}.json", json_encode(['instance_path' => "/instances/{$token}"], JSON_THROW_ON_ERROR));
    }

    return $folder;
}

function removeWorkerFixtures(string $folder): void
{
    foreach (range(1, 4) as $token) {
        unlink("{$folder}/{$token}.json");
    }

    rmdir($folder);
}

/**
 * Reads the instance path of the fixtures in a new PHP process, because Fixtures keeps its first result.
 *
 * @param array<string, string> $environment
 *
 * @return string The instance path, or the message of the exception.
 */
function workerInstance(string $folder, array $environment): string
{
    $code = 'require $argv[1]; try { echo ' . Fixtures::class . '::get()->instancePath(); } catch (RuntimeException $exception) { echo $exception->getMessage(); }';
    $command = [PHP_BINARY, '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php'];
    $environment = ['PATH' => (string) getenv('PATH'), 'HTTP_TEST_FIXTURES_DIR' => $folder, ...$environment];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    assert(is_resource($process));
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);

    return $output;
}

/**
 * @return array<string, string> The instance path or the message for each token.
 */
function workerInstances(string $folder, ?string $processes, string ...$tokens): array
{
    $instances = [];
    foreach ($tokens as $token) {
        $environment = ['TEST_TOKEN' => $token];
        if ($processes !== null) {
            $environment['HTTP_TEST_PROCESSES'] = $processes;
        }

        $instances[$token] = workerInstance($folder, $environment);
    }

    return $instances;
}

const NO_WORKER_TOKEN = 'The HTTP suite requires a Pest worker token.';

it('gives each worker token from 1 to HTTP_TEST_PROCESSES its own fixture file', function (): void {
    $folder = workerFixturesFolder();

    try {
        expect(workerInstances($folder, '4', '1', '2', '3', '4'))->toBe([
            '1' => '/instances/1',
            '2' => '/instances/2',
            '3' => '/instances/3',
            '4' => '/instances/4',
        ]);
    } finally {
        removeWorkerFixtures($folder);
    }
});

it('refuses an empty worker token, 0 and a token above HTTP_TEST_PROCESSES', function (): void {
    $folder = workerFixturesFolder();

    try {
        expect(workerInstances($folder, '4', '', '0', '5', '03', ' 3'))->toBe(array_fill_keys(['', '0', '5', '03', ' 3'], NO_WORKER_TOKEN))
            ->and(workerInstance($folder, ['HTTP_TEST_PROCESSES' => '4']))->toBe(NO_WORKER_TOKEN)
            ->and(workerInstances($folder, '2', '2', '3'))->toBe(['2' => '/instances/2', '3' => NO_WORKER_TOKEN]);
    } finally {
        removeWorkerFixtures($folder);
    }
});

it('accepts worker token 1 only when HTTP_TEST_PROCESSES is not set, as the HTTP scripts', function (): void {
    $folder = workerFixturesFolder();

    try {
        expect(workerInstances($folder, null, '1', '2'))->toBe(['1' => '/instances/1', '2' => NO_WORKER_TOKEN]);
    } finally {
        removeWorkerFixtures($folder);
    }
});
