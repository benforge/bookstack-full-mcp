<?php

declare(strict_types=1);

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
        'insights' => 'phpinsights analyse module src tests scripts --no-interaction',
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

function checkCoveragePolicy(string $root): void
{
    $reference = integerConstants("$root/scripts/check-line-coverage.php");
    $covered = $reference['REFERENCE_COVERED_LINES'] ?? 0;
    $total = $reference['REFERENCE_EXECUTABLE_LINES'] ?? 0;
    if ($total < 1 || $covered > $total || $covered * 1293 < $total * 1198) {
        throw new RuntimeException('Coverage floor must be at least 1198 / 1293.');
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
