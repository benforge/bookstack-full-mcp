<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__) . '/vendor/autoload.php';

/** @return list<string> */
function sourceFiles(string $root): array
{
    if (file_exists("$root/.git")) {
        $command = ['git', '-C', $root, 'ls-files', '-z', '--cached', '--others', '--exclude-standard'];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot list repository files.');
        }

        $paths = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $paths === false) {
            throw new RuntimeException('Cannot list repository files.');
        }

        return explode("\0", rtrim($paths, "\0"));
    }

    $directories = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        $directories,
        static fn (SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), [
            '.git', '.paperclip', '.phpstan.cache', '.phpunit.cache', '.rector.cache', 'node_modules', 'vendor',
        ], true),
    ));

    $paths = [];
    foreach ($files as $file) {
        $paths[] = substr($file->getPathname(), strlen($root) + 1);
    }

    sort($paths);

    return $paths;
}

/** @return list<string> */
function phpMarkers(string $source, string $path): array
{
    $issues = [];
    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is('@')) {
            $issues[] = "$path:$token->line PHP error suppression";
        } elseif ($token->is([T_COMMENT, T_DOC_COMMENT])
            && preg_match('~(?:@(?:phpstan-ignore|psalm-(?:suppress|ignore)|codeCoverageIgnore|noinspection)|phpcs:\s*(?:ignore|disable))~i', $token->text) === 1) {
            $issues[] = "$path:$token->line analysis suppression";
        }
    }

    if (str_ends_with($path, '.blade.php')) {
        return $issues;
    }

    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $nodes = $parser->parse($source) ?? [];
    $finder = new NodeFinder();
    $calls = $finder->find($nodes, static fn (Node $node): bool => $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall);
    foreach ($calls as $call) {
        $name = $call->name instanceof Identifier ? $call->name->toLowerString() : '';
        $line = $call->getStartLine();
        if (str_starts_with($path, 'tests/') && in_array($name, ['skip', 'skipif', 'skipunless', 'marktestskipped', 'marktestincomplete', 'todo'], true)) {
            $issues[] = "$path:$line skipped test";
        } elseif (in_array($name, ['withskip', 'addpathtoexclude', 'addpathstoexclude', 'addpathregextoexclude', 'addpathregexestoexclude'], true)) {
            $issues[] = "$path:$line targeted analysis exclusion";
        } elseif (in_array($name, ['ignoreunknownclassesregex', 'ignoreunknownclasses', 'ignoreunknownfunctions', 'ignoreunknownfunctionsregex', 'ignoreerrors'], true)) {
            $issues[] = "$path:$line analysis suppression";
        }
    }

    if ($path === 'phpinsights.php') {
        $issues = [...$issues, ...insightsThresholds($finder, $nodes)];
    }

    return $issues;
}

/**
 * @param list<Node> $nodes
 * @return list<string>
 */
function insightsThresholds(NodeFinder $finder, array $nodes): array
{
    $floors = ['min-quality' => 82, 'min-complexity' => 83, 'min-architecture' => 94, 'min-style' => 87];
    $values = [];
    foreach ($finder->findInstanceOf($nodes, Node\ArrayItem::class) as $item) {
        if ($item->key instanceof Node\Scalar\String_ && array_key_exists($item->key->value, $floors)) {
            $values[$item->key->value][] = $item->value instanceof Node\Scalar\Int_ ? $item->value->value : null;
        }
    }

    $issues = [];
    foreach ($floors as $name => $floor) {
        $matches = $values[$name] ?? [];
        if (count($matches) !== 1 || !is_int($matches[0]) || $matches[0] < $floor) {
            $issues[] = "phpinsights.php: $name is below $floor or is missing.";
        }
    }

    return $issues;
}

/** @return list<string> */
function configurationMarkers(string $source, string $path): array
{
    $issues = [];
    $patterns = [];
    if (str_ends_with($path, '.neon')) {
        $patterns = [
            'targeted analysis exclusion' => '~^\s*(?:excludePaths|exclude_analyse):~m',
            'analysis suppression' => '~^\s*ignoreErrors:~m',
            'analysis baseline' => '~^\s*-\s*[^#\r\n]*baseline[^#\r\n]*\.neon\b~mi',
        ];
    } elseif (str_ends_with($path, '.sh')) {
        $patterns = ['analysis suppression' => '~^\h*#\h*shellcheck\h+disable=~m'];
    } elseif (str_starts_with($path, '.github/') && preg_match('~\.ya?ml$~', $path) === 1) {
        $patterns = ['analysis suppression' => '~(?:^|\h)#\h*zizmor:\h*ignore\[~m'];
        if (str_starts_with($path, '.github/workflows/')) {
            $workflow = Yaml::parse($source);
            foreach (is_array($workflow) ? ($workflow['jobs'] ?? []) : [] as $job) {
                if (is_array($job) && jobToleratesFailure($job)) {
                    $issues[] = "$path: tolerated CI failure";
                }
            }
        }
    }

    foreach ($patterns as $label => $pattern) {
        if (preg_match($pattern, $source) === 1) {
            $issues[] = "$path: $label";
        }
    }

    return $issues;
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

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false || !is_dir($root)) {
    fwrite(STDERR, "Repository directory does not exist.\n");
    exit(2);
}

$issues = [];
foreach (sourceFiles($root) as $path) {
    if (!is_file("$root/$path")) {
        continue;
    }

    if (preg_match('~(?:^|/)[^/]*baseline[^/]*\.(?:neon|xml|json)$~i', $path) === 1) {
        $issues[] = "$path: analysis baseline";
    }

    if (preg_match('~\.(?:php|sh|neon|ya?ml)$~', $path) !== 1) {
        continue;
    }

    $source = file_get_contents("$root/$path");
    if ($source === false) {
        throw new RuntimeException("Cannot read $path.");
    }

    $found = str_ends_with($path, '.php') ? phpMarkers($source, $path) : configurationMarkers($source, $path);
    $issues = [...$issues, ...$found];
}

if (!is_file("$root/phpinsights.php")) {
    $issues[] = 'Missing phpinsights.php with the approved scores.';
}

if ($issues !== []) {
    fwrite(STDERR, implode("\n", $issues) . "\n");
    exit(1);
}
