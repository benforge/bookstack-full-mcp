<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\BadgeInsights;
use PhpParser\Node\Const_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

require_once dirname(__DIR__) . '/vendor/autoload.php';

function policySource(string $path): string
{
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException("Cannot read $path.");
    }

    return $source;
}

function checkComposerSteps(string $root): void
{
    $manifest = json_decode(policySource("$root/composer.json"), true, flags: JSON_THROW_ON_ERROR);
    $scripts = is_array($manifest) ? ($manifest['scripts'] ?? null) : null;
    $steps = is_array($scripts) ? ($scripts['check-steps'] ?? null) : null;
    if (! is_array($steps)) {
        throw new RuntimeException('Missing required composer check script.');
    }

    $required = [
        '@markers', 'scripts/check-http.sh', '@composer validate --no-interaction', '@composer audit --no-interaction',
        '@analyse', '@rector', '@deps', '@insights', '@bounds', '@coverage',
        'bash scripts/test-harness-guards.sh', '@check-standalone',
    ];
    foreach ($required as $step) {
        if (! in_array($step, $steps, true)) {
            throw new RuntimeException("Missing required composer check step: $step");
        }
    }

    checkComposerAliases($scripts);
}

/** @param array<array-key, mixed> $scripts */
function checkComposerAliases(array $scripts): void
{
    $required = [
        'check' => [
            'Composer\\Config::disableProcessTimeout',
            'scripts/harness-lock.sh "$PHP_BINARY" "$COMPOSER_BINARY" run-script check-steps',
        ],
        'markers' => '@php scripts/check-markers.php',
        'analyse' => ['@php scripts/link-testbench-vendor.php', 'phpstan analyse --no-progress'],
        'rector' => 'rector process --dry-run --no-progress-bar',
        'deps' => 'composer-dependency-analyser',
        'insights' => "phpinsights analyse module src tests scripts --no-interaction --format=console --format='" . BadgeInsights::class . "'",
        'bounds' => '@php scripts/check-source-bounds.php',
        'coverage' => ['Composer\\Config::disableProcessTimeout', 'scripts/check-coverage.sh'],
    ];
    foreach ($required as $alias => $command) {
        if (($scripts[$alias] ?? null) !== $command) {
            throw new RuntimeException("Required composer check command changed: @$alias");
        }
    }
}

/** @return array<string, int> */
function integerConstants(string $file): array
{
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $nodes = $parser->parse(policySource($file)) ?? [];
    $constants = [];
    foreach ((new NodeFinder())->findInstanceOf($nodes, Const_::class) as $constant) {
        if ($constant->value instanceof Int_) {
            $constants[$constant->name->toString()] = $constant->value->value;
        }
    }

    return $constants;
}

function checkBoundsPolicy(string $root): void
{
    $limits = integerConstants("$root/scripts/check-source-bounds.php");
    foreach (['MAX_METHOD_LINES' => 30, 'MAX_CLASS_LINES' => 250, 'MAX_METHOD_COMPLEXITY' => 8, 'MAX_CLASS_AVERAGE_COMPLEXITY' => 5] as $name => $limit) {
        $value = $limits[$name] ?? 0;
        if ($value < 1 || $value > $limit) {
            throw new RuntimeException("$name must be at most $limit and greater than zero.");
        }
    }
}

/**
 * Run the coverage check on reports with one uncovered line. A search for the
 * text of its final comparison would accept a change of the totals before it.
 */
function checkCoveragePolicy(string $root): void
{
    probeCoverage($root, false);
    probeCoverage($root, true);
}

function probeCoverage(string $root, bool $partial): void
{
    $work = sys_get_temp_dir() . '/bsfm-coverage-policy-' . bin2hex(random_bytes(8));
    try {
        writeCoverageFixture($work, $partial);
        $process = proc_open(
            [PHP_BINARY, "$root/scripts/check-line-coverage.php", $work, "$work/src"],
            [1 => ['file', '/dev/null', 'w'], 2 => STDERR],
            $pipes,
        );
        $status = is_resource($process) ? proc_close($process) : null;
    } finally {
        removeCoverageFixture($work);
    }

    if ($status === 0) {
        throw new RuntimeException('Coverage must require all executable lines.');
    }

    if ($status !== 1) {
        throw new RuntimeException('Cannot run the coverage probe on its reports.');
    }
}

/**
 * Leave line 2 uncovered. For partial coverage, add a unit hit on line 3.
 */
function writeCoverageFixture(string $work, bool $partial): void
{
    $source = "$work/src/Probe.php";
    $name = htmlspecialchars($source, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $code = "<?php\necho 'probe';\n" . ($partial ? "echo 'covered';\n" : '');
    $hit = $partial ? '<line type="stmt" num="3" count="1"/>' : '';
    $http = json_encode(['Probe.php' => ['sha256' => hash('sha256', $code), 'lines' => []]], JSON_THROW_ON_ERROR);
    $files = [
        $source => $code,
        "$work/unit.xml" => "<coverage><project><file name=\"$name\"><line type=\"stmt\" num=\"2\" count=\"0\"/>$hit</file></project></coverage>",
        "$work/http-0/http-policy" => $http,
        "$work/http-1/http-policy" => $http,
    ];
    foreach ($files as $path => $content) {
        if ((! is_dir(dirname($path)) && ! mkdir(dirname($path), 0700, true)) || file_put_contents($path, $content) === false) {
            throw new RuntimeException("Cannot write $path.");
        }
    }
}

function removeCoverageFixture(string $work): void
{
    if (! is_dir($work)) {
        return;
    }

    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item instanceof SplFileInfo && ! ($item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()))) {
            throw new RuntimeException("Cannot remove {$item->getPathname()}.");
        }
    }

    if (! rmdir($work)) {
        throw new RuntimeException("Cannot remove $work.");
    }
}

function checkPhpunitPolicy(string $root): void
{
    foreach (['phpunit.xml', 'phpunit.http.xml', 'phpunit.mutation.xml'] as $file) {
        $document = simplexml_load_string(policySource("$root/$file"), options: LIBXML_NONET);
        if ($document === false || (string) $document['failOnDeprecation'] !== 'true') {
            throw new RuntimeException("$file must set failOnDeprecation=\"true\".");
        }
    }
}

function checkHarnessPolicy(string $root): void
{
    checkComposerSteps($root);
    $phpstan = policySource("$root/phpstan.neon");
    if (preg_match_all('~^\h*level:\h*([^#\r\n]+)~m', $phpstan, $matches) !== 1 || trim($matches[1][0]) !== '10') {
        throw new RuntimeException('PHPStan level must be 10.');
    }

    checkBoundsPolicy($root);
    checkCoveragePolicy($root);
    checkPhpunitPolicy($root);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    try {
        checkHarnessPolicy(dirname(__DIR__));
    } catch (RuntimeException | JsonException | PhpParser\Error $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(1);
    }
}
