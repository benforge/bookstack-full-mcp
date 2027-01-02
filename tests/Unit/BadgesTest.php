<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/**
 * @return array{checks: array<string, array<string, mixed>>, files: list<string>, mutation: array<string, array<string, list<int>>>, conformance: array<string, bool>, ...}
 */
function badgeExample(): array
{
    $harness = ['coverage' => [1, 1], 'tests' => true, 'phpstan' => true,
        'insights' => [[9, 10], [89999, 100000], [8, 10], [7999, 10000]]];
    $scores = ['a' => [9, 9], 'b' => [1, 1], 'c' => [6, 10]];

    return [
        'checks' => array_fill_keys(['locked', 'lowest', 'latest'], $harness),
        'profiles' => ['x', 'y', 'z'], 'conformance' => ['x' => true, 'y' => true, 'z' => true],
        'inventory' => ['version' => 'v42', 'routes' => ['GET /a', 'GET /b']],
        'routes' => "| `GET /a` | x | x | x | x | x | `FooTest.php: reads` |\n| `GET /b` | x | x | x | x | x | |",
        'phpstan' => "parameters:\n    level: 8",
        'files' => ['a', 'b', 'c'], 'age' => 129600,
        'batches' => [
            ['name' => 'a', 'domain' => 'rights', 'files' => ['a']],
            ['name' => 'b', 'domain' => 'oauth', 'files' => ['b']],
            ['name' => 'c', 'domain' => 'other', 'files' => ['c']],
        ],
        'mutation' => array_fill_keys(['locked', 'lowest', 'latest'], $scores),
    ];
}

/**
 * @param array<string, mixed> $data
 *
 * @return array<string, array{string, string, string}|null>
 */
function badgesFor(array $data): array
{
    $input = escapeshellarg(json_encode($data, JSON_THROW_ON_ERROR));
    exec("printf %s {$input} | python3 -I scripts/badges.py", $lines, $code);
    Assert::assertSame(0, $code);
    /** @var array<string, array{string, string, string}|null> $badges */
    $badges = json_decode(implode("\n", $lines), true, flags: JSON_THROW_ON_ERROR);

    Assert::assertCount(10, $badges);

    return $badges;
}

it('truncates the lowest ratios and pools mutants before comparing the resolutions', function (): void {
    $data = badgeExample();
    $data['checks']['latest']['coverage'] = [99999, 100000];
    $data['mutation']['lowest']['a'] = [9998, 9999];
    Assert::assertSame([
        'coverage' => ['Test coverage', '99.99%', 'red'],
        'security' => ['Security mutation score', '99.99%', 'red'],
        'mutation' => ['Mutation score', '80.00%', 'orange'],
        'routes' => ['BookStack v42 API', '1 / 2 routes tested', 'red'],
        'mcp' => ['Official MCP tests', 'passed', 'green'],
        'phpstan' => ['PHPStan', 'level 8', 'green'],
        'quality' => ['Code quality', '90.00%', 'green'],
        'simplicity' => ['Code simplicity', '89.99%', 'orange'],
        'architecture' => ['Architecture', '80.00%', 'orange'],
        'style' => ['Code style', '79.99%', 'red'],
    ], badgesFor($data));
});

it('shows only the applicable mutation scores', function (int $tested, bool $complete, bool $security, bool $project): void {
    $data = badgeExample();
    $data['mutation']['locked']['c'] = [$tested, 10];
    if (!$complete) {
        $data['files'][] = 'missing';
    }
    $result = badgesFor($data);
    Assert::assertSame($security, isset($result['security']));
    Assert::assertSame($project, isset($result['mutation']));
})->with([[10, false, true, false], [5, true, true, false], [6, true, true, true], [8, true, false, true]]);

it('rejects stale nights and failed, missing or invalid checks', function (): void {
    $data = badgeExample();
    $data['age'] = 129601;
    $data['checks']['lowest'] = ['phpstan' => false, 'tests' => false, 'coverage' => 'invalid'];
    $data['conformance']['z'] = false;
    $badges = badgesFor($data);
    foreach ($badges as $badge) {
        Assert::assertNotNull($badge);
        Assert::assertSame('red', $badge[2]);
        Assert::assertContains($badge[1], ['failed', 'no result']);
    }
    Assert::assertSame('failed', $badges['mcp'][1]);
    Assert::assertSame('failed', $badges['phpstan'][1]);
});

it('rejects a partial night even when the project score would hide security', function (): void {
    $data = badgeExample();
    unset($data['mutation']['lowest']['a']);
    $result = badgesFor($data);
    foreach (['security', 'mutation'] as $name) {
        Assert::assertNotNull($result[$name]);
        Assert::assertSame('red', $result[$name][2]);
    }
});

it('rejects a failed test run even with complete line counts', function (): void {
    $data = badgeExample();
    $data['checks']['latest']['tests'] = false;
    Assert::assertSame(['Test coverage', 'failed', 'red'], badgesFor($data)['coverage']);
});

it('matches the PHP Insights display when truncated to tenths', function (): void {
    $data = badgeExample();
    $data['checks']['locked']['insights'] = [[82, 100], [887, 1002], [16, 17], [73, 83]];
    $data['checks'] = array_fill_keys(['locked', 'lowest', 'latest'], $data['checks']['locked']);
    $badges = badgesFor($data);
    foreach (['quality' => '82.00%', 'simplicity' => '88.52%', 'architecture' => '94.11%', 'style' => '87.95%'] as $name => $score) {
        Assert::assertNotNull($badges[$name]);
        Assert::assertSame($score, $badges[$name][1]);
    }
});
