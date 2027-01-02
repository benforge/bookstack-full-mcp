<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/check-policy.php';

/** @return list<string> */
function trackedPaths(string $root): array
{
    $command = ['git', '-C', $root, 'ls-files', '-z', '--cached', '--others', '--exclude-standard'];
    $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
    if (! is_resource($process) || ! is_resource($pipes[1] ?? null)) {
        throw new RuntimeException('Cannot list repository files.');
    }

    $paths = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $paths === false) {
        throw new RuntimeException('Cannot list repository files.');
    }

    return explode("\0", rtrim($paths, "\0"));
}

/** @return iterable<string> */
function sourceFiles(string $root): iterable
{
    if (file_exists("$root/.git")) {
        yield from trackedPaths($root);

        return;
    }

    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => ! $file->isDir() || ! in_array($file->getFilename(), [
            '.git', '.paperclip', '.phpstan.cache', '.phpunit.cache', '.rector.cache', 'node_modules', 'vendor',
        ], true),
    ));
    foreach ($files as $file) {
        if ($file instanceof SplFileInfo) {
            yield substr($file->getPathname(), strlen($root) + 1);
        }
    }
}

/** @return iterable<string> */
function tokenMarkers(string $source, string $path): iterable
{
    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is('@')) {
            yield "$path:$token->line PHP error suppression";
        } elseif ($token->is([T_COMMENT, T_DOC_COMMENT])
            && preg_match('~(?:@(?:phpstan-ignore|psalm-(?:suppress|ignore)|codeCoverageIgnore|codingStandardsIgnore|noinspection)|phpcs:\s*(?:ignore|disable))~i', $token->text) === 1) {
            yield "$path:$token->line analysis suppression";
        }
    }
}

/** @param array<Node\Arg> $args */
function singleArrayValue(array $args): ?Expr
{
    foreach ($args as $arg) {
        if ($arg->name?->toString() === 'message') {
            continue;
        }

        if ($arg->unpack || ! $arg->value instanceof Expr\Array_ || count($arg->value->items) !== 1) {
            return null;
        }

        $item = $arg->value->items[0];

        return $item->unpack ? null : $item->value;
    }

    return null;
}

function negativeArrayReason(?Expr $value, string $method): ?string
{
    if ($value === null) {
        return 'Use a literal array with one item';
    }

    // Only toHaveKeys() expands a nested array into separate key paths.
    return $method === 'tohavekeys' && $value instanceof Expr\Array_
        ? 'Use one negative toHaveKey() call per key' : null;
}

function isNotProperty(Expr $expr): bool
{
    return ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch)
        && $expr->name instanceof Identifier && $expr->name->toString() === 'not';
}

function isNegativeExpectation(Expr\CallLike $call, string $path): bool
{
    return str_starts_with($path, 'tests/')
        && ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)
        && isNotProperty($call->var) && ! $call->isFirstClassCallable();
}

/** @return iterable<string> */
function negativeExpectationMarkers(Expr\CallLike $call, Identifier $method, string $path): iterable
{
    if (! isNegativeExpectation($call, $path)) {
        return;
    }

    // Pest negates the whole call. One missing value makes the negative expectation pass.
    $args = $call->getArgs();

    $name = $method->toLowerString();
    $reason = match ($name) {
        'tocontain', 'tocontainequal' => count($args) > 1 || ($args[0]->unpack ?? false)
            ? 'Use one negative expectation per value' : null,
        'tohavekeys', 'tohaveproperties', 'tomatcharray' => negativeArrayReason(singleArrayValue($args), $name),
        default => null,
    };
    if ($reason !== null) {
        yield "$path:{$method->getStartLine()} $reason ($method)";
    }
}

function callMarker(string $name, string $path): ?string
{
    if (str_starts_with($path, 'tests/')) {
        $testMarker = match ($name) {
            'skip', 'skipif', 'skipunless', 'marktestskipped', 'marktestincomplete', 'todo' => 'skipped test',
            'only' => 'exclusive test selection',
            default => null,
        };
        if ($testMarker !== null) {
            return $testMarker;
        }
    }

    return match ($name) {
        'ignoring', 'withskip', 'withskippath', 'withskippaths', 'addpathtoexclude', 'addpathstoexclude',
        'addpathregextoexclude', 'addpathregexestoexclude' => 'targeted analysis exclusion',
        'ignoreunknownclassesregex', 'ignoreunknownclasses', 'ignoreunknownfunctions', 'ignoreunknownfunctionsregex',
        'ignoreerrors', 'ignoreerrorsonpackage', 'ignoreerrorsonpath' => 'analysis suppression',
        default => null,
    };
}

/**
 * @phpstan-assert-if-true (Expr\MethodCall|Expr\StaticCall|Expr\NullsafeMethodCall)&object{name: Identifier} $node
 */
function isNamedCall(Node $node): bool
{
    return ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\NullsafeMethodCall)
        && $node->name instanceof Identifier;
}

/**
 * @param array<Node> $nodes
 * @return iterable<string>
 */
function phpCalls(NodeFinder $finder, array $nodes, string $path, bool $mutationConfig): iterable
{
    foreach ($finder->find($nodes, static fn (Node $node): bool => $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\NullsafeMethodCall) as $call) {
        if (! isNamedCall($call)) {
            continue;
        }

        $name = $call->name->toLowerString();
        yield from negativeExpectationMarkers($call, $call->name, $path);

        if ($mutationConfig && isMutationFilter($name, count($call->args))) {
            yield "$path:{$call->name->getStartLine()} mutation scope ($call->name)";
        }

        $label = callMarker($name, $path);
        if ($label !== null) {
            yield "$path:{$call->getStartLine()} $label ($name)";
        }
    }

    foreach ($finder->findInstanceOf($nodes, Node\Attribute::class) as $attribute) {
        if (strtolower($attribute->name->getLast()) === 'codecoverageignore') {
            yield "$path:{$attribute->getStartLine()} analysis suppression (CodeCoverageIgnore)";
        }
    }
}

/**
 * @param array<Node> $nodes
 * @return iterable<string>
 */
function insightsPolicy(NodeFinder $finder, array $nodes): iterable
{
    $floors = ['min-quality' => 82, 'min-complexity' => 83, 'min-architecture' => 94, 'min-style' => 87];
    $values = [];
    foreach ($finder->findInstanceOf($nodes, Node\ArrayItem::class) as $item) {
        if (! $item->key instanceof Node\Scalar\String_) {
            continue;
        }

        $key = $item->key->value;
        if (in_array($key, ['exclude', 'remove'], true)) {
            yield "phpinsights.php: targeted analysis exclusion ($key)";
        }

        $values[$key][] = $item->value instanceof Node\Scalar\Int_ ? $item->value->value : null;
    }

    foreach ($floors as $name => $floor) {
        $matches = $values[$name] ?? [];
        if (count($matches) !== 1 || ($matches[0] ?? 0) < $floor) {
            yield "phpinsights.php: $name is below $floor or is missing.";
        }
    }
}

/** @return iterable<string> */
function phpMarkers(string $source, string $path): iterable
{
    // Pest reads the source lines directly, including PHP strings.
    foreach (explode("\n", $source) as $index => $line) {
        if (str_contains($line, '@pest-' . 'mutate-ignore')) {
            yield "$path:" . ($index + 1) . ' mutation suppression';
        }
    }

    yield from tokenMarkers($source, $path);
    if (str_ends_with($path, '.blade.php')) {
        return;
    }

    $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
    $finder = new NodeFinder();
    $mutationConfig = isMutationConfig($path) || preg_match('~(?:->|::)\s*(?:mutate|mutation|globalConfiguration|testConfiguration)\b|Pest\\\\Mutate\b~i', $source) === 1;
    yield from phpCalls($finder, $nodes, $path, $mutationConfig);
    yield from mutationTargets($finder, $nodes, $path);
    if ($path === 'phpinsights.php') {
        yield from insightsPolicy($finder, $nodes);
    }
}

/** @return array<string, string> */
function markerPatterns(string $path): array
{
    return match (true) {
        str_ends_with($path, '.neon') => [
            'targeted analysis exclusion' => '~^\s*(?:excludePaths|exclude_analyse):~m',
            'analysis suppression' => '~^\s*ignoreErrors:~m',
            'analysis baseline' => '~^\s*-\s*[^#\r\n]*baseline[^#\r\n]*\.neon\b~mi',
        ],
        str_ends_with($path, '.sh') => ['analysis suppression' => '~^\h*#\h*shellcheck\h+disable=~m'],
        str_starts_with($path, '.github/') => ['analysis suppression' => '~(?:^|\h)#\h*zizmor:\h*ignore\[~m'],
        default => [],
    };
}

/** @param array<array-key, mixed> $job */
function jobToleratesFailure(array $job): bool
{
    if (array_key_exists('continue-on-error', $job) && $job['continue-on-error'] !== false) {
        return true;
    }

    foreach (is_array($job['steps'] ?? null) ? $job['steps'] : [] as $step) {
        if (is_array($step) && array_key_exists('continue-on-error', $step) && $step['continue-on-error'] !== false) {
            return true;
        }
    }

    return false;
}

/** @return iterable<string> */
function workflowMarkers(string $source, string $path): iterable
{
    $workflow = Yaml::parse($source);
    $jobs = is_array($workflow) ? ($workflow['jobs'] ?? null) : null;
    foreach (is_array($jobs) ? $jobs : [] as $job) {
        if (is_array($job) && jobToleratesFailure($job)) {
            yield "$path: tolerated CI failure";
        }
    }
}

/** @return iterable<string> */
function configurationMarkers(string $source, string $path): iterable
{
    foreach (markerPatterns($path) as $label => $pattern) {
        if (preg_match($pattern, $source) === 1) {
            yield "$path: $label";
        }
    }

    if (str_starts_with($path, '.github/workflows/') && preg_match('~\.ya?ml$~', $path) === 1) {
        yield from workflowMarkers($source, $path);
    }

    if (preg_match('~(?:^|/)phpunit[^/]*\.xml(?:\.dist)?$~', $path) === 1) {
        $document = simplexml_load_string($source, options: LIBXML_NONET);
        if ($document === false) {
            throw new RuntimeException("Cannot parse $path.");
        }

        yield from phpunitMarkers($document, $path);
    }
}

/** @return iterable<string> */
function phpunitMarkers(SimpleXMLElement $document, string $path): iterable
{
    $mutation = $path === 'phpunit.mutation.xml';
    $nodes = $document->xpath($mutation ? '//exclude | //source/include/*' : '//exclude');
    if (! is_array($nodes)) {
        throw new RuntimeException("Cannot read the source scope in $path.");
    }

    foreach ($nodes as $node) {
        if ($node->getName() === 'directory' && in_array(trim((string) $node), ['src', 'src/', './src', './src/'], true) && count($node->attributes() ?? []) === 0) {
            continue;
        }

        $line = dom_import_simplexml($node)->getLineNo();
        $label = $mutation ? 'mutation scope' : 'targeted PHPUnit exclusion';
        yield "$path:$line $label ({$node->getName()})";
    }
}

/**
 * A --do-not-fail-on-... option of PHPUnit cancels the failure settings of the XML configuration.
 *
 * @return iterable<string>
 */
function failureOverrides(string $source, string $path): iterable
{
    // -{2} keeps the option out of this file, which the check also reads.
    preg_match_all('~-{2}do-not-fail-on-[a-z-]+~', $source, $matches);
    foreach (array_unique($matches[0]) as $option) {
        yield "$path: test failure override ($option)";
    }
}

/**
 * @param array<Node> $nodes
 * @return iterable<string>
 */
function mutationTargets(NodeFinder $finder, array $nodes, string $path): iterable
{
    foreach ($finder->findInstanceOf($nodes, Expr\FuncCall::class) as $call) {
        if ($call->name instanceof Node\Name && strtolower($call->name->getLast()) === 'mutates') {
            yield "$path:{$call->getStartLine()} mutation scope (mutates)";
        }
    }
}

function isMutationFilter(string $name, int $arguments): bool
{
    // Pest also accepts the zero-mutation override as the second argument of min().
    return ($name === 'min' && $arguments > 1) || in_array($name, [
        'coveredonly', 'ignore', 'except', 'mutator', 'mutators', 'class', 'mutationid', 'ignoreminscoreonzeromutations', 'path',
    ], true);
}

function isMutationConfig(string $path): bool
{
    return preg_match('~(?:^|/)\.?(?:phpunit\.mutation|pest|mutate|mutation)(?:[.-][^/]*)?$~i', $path) === 1;
}

/** @return iterable<string> */
function mutationMarkers(string $source, string $path): iterable
{
    // The plugin also accepts the singular mutator and the short id option.
    $pattern = '-{2}(?:covered-only|ignore-min-score-on-zero-mutations|ignore|except|mutators?|class|mutation-id|id)(?![\w-])';
    if (isMutationConfig($path)) {
        $pattern .= '|(?<![\w-])(?:pest[_-]mutate[_-])?'
            . '(?:covered[_-]?only|paths[_-]to[_-]ignore|ignore|except|excluded[_-]mutators|mutators?|class(?:es)?|mutation[_-]?id'
            . '|ignore[_-]?min[_-]?score[_-]?on[_-]?zero[_-]?mutations)(?=["\x27]|\s*[:=>])';
    }

    foreach (explode("\n", $source) as $index => $line) {
        preg_match_all("~$pattern~i", $line, $matches);
        foreach ($matches[0] as $option) {
            yield "$path:" . ($index + 1) . " mutation scope ($option)";
        }
    }
}

/** @return iterable<string> */
function fileMarkers(string $root, string $path): iterable
{
    if (! is_file("$root/$path")) {
        return;
    }

    if (preg_match('~(?:^|/)[^/]*baseline[^/]*\.(?:neon|xml|json)$~i', $path) === 1) {
        yield "$path: analysis baseline";
    }

    if (! str_starts_with($path, 'scripts/') && preg_match('~\.(?:php|sh|bash|neon|ya?ml|xml|json|py|js)(?:\.dist)?$~', $path) !== 1) {
        return;
    }

    $source = policySource("$root/$path");
    yield from mutationMarkers($source, $path);
    yield from failureOverrides($source, $path);
    if (preg_match('~\.(?:json|py)$~', $path) === 1) {
        return;
    }

    yield from str_ends_with($path, '.php') ? phpMarkers($source, $path) : configurationMarkers($source, $path);
}

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false || ! is_dir($root)) {
    fwrite(STDERR, "Repository directory does not exist.\n");
    exit(2);
}

try {
    if (! isset($argv[1])) {
        checkHarnessPolicy($root);
    }

    $valid = is_file("$root/phpinsights.php");
    if (! $valid) {
        fwrite(STDERR, "Missing phpinsights.php with the approved scores.\n");
    }

    foreach (sourceFiles($root) as $path) {
        foreach (fileMarkers($root, $path) as $issue) {
            fwrite(STDERR, $issue . "\n");
            $valid = false;
        }
    }

    exit($valid ? 0 : 1);
} catch (RuntimeException | JsonException | PhpParser\Error $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
