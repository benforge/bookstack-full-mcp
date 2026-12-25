<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

const MAX_METHOD_LINES = 30;
const MAX_CLASS_LINES = 250;
const MAX_METHOD_COMPLEXITY = 8;
const MAX_CLASS_AVERAGE_COMPLEXITY = 5;

function isDecision(Node $node): bool
{
    return isControlDecision($node) || isBranch($node) || isExpressionDecision($node);
}

function isControlDecision(Node $node): bool
{
    return $node instanceof Stmt\If_
        || $node instanceof Stmt\ElseIf_
        || $node instanceof Stmt\For_
        || $node instanceof Stmt\Foreach_
        || $node instanceof Stmt\While_
        || $node instanceof Stmt\Do_
        || $node instanceof Stmt\Catch_;
}

function isBranch(Node $node): bool
{
    return ($node instanceof Stmt\Case_ && $node->cond !== null)
        || ($node instanceof Node\MatchArm && $node->conds !== null);
}

function isExpressionDecision(Node $node): bool
{
    return $node instanceof Expr\Ternary
        || $node instanceof Expr\BinaryOp\BooleanAnd
        || $node instanceof Expr\BinaryOp\BooleanOr
        || $node instanceof Expr\BinaryOp\LogicalAnd
        || $node instanceof Expr\BinaryOp\LogicalOr;
}

function checkLength(string $label, Node $node, int $maximum): bool
{
    $length = $node->getEndLine() - $node->getStartLine() + 1;
    if ($length <= $maximum) {
        return true;
    }

    fwrite(STDERR, sprintf("%s has %d lines (maximum %d)\n", $label, $length, $maximum));

    return false;
}

function checkCallable(string $label, Stmt\ClassMethod|Stmt\Function_ $callable, NodeFinder $finder): bool
{
    $valid = checkLength($label, $callable, MAX_METHOD_LINES);
    $complexity = complexity($callable, $finder);
    if ($complexity > MAX_METHOD_COMPLEXITY) {
        fwrite(STDERR, sprintf("%s has complexity %d (maximum %d)\n", $label, $complexity, MAX_METHOD_COMPLEXITY));

        return false;
    }

    return $valid;
}

function complexity(Stmt\ClassMethod|Stmt\Function_ $callable, NodeFinder $finder): int
{
    return 1 + count($finder->find($callable->stmts ?? [], isDecision(...)));
}

/** @param list<int> $complexities */
function checkClassAverage(string $path, array $complexities): bool
{
    if ($complexities === [] || array_sum($complexities) <= MAX_CLASS_AVERAGE_COMPLEXITY * count($complexities)) {
        return true;
    }

    $average = array_sum($complexities) / count($complexities);
    fwrite(STDERR, sprintf("%s has average method complexity %.2f (maximum %d)\n", $path, $average, MAX_CLASS_AVERAGE_COMPLEXITY));

    return false;
}

function checkClass(string $path, Stmt\ClassLike $class, NodeFinder $finder): bool
{
    $valid = checkLength($path, $class, MAX_CLASS_LINES);
    $complexities = [];
    foreach ($class->getMethods() as $method) {
        $valid = checkCallable($path . '::' . $method->name, $method, $finder) && $valid;
        if ($method->stmts !== null) {
            $complexities[] = complexity($method, $finder);
        }
    }

    return checkClassAverage($path, $complexities) && $valid;
}

function checkFile(string $label, string $source, Parser $parser, NodeFinder $finder): bool
{
    $nodes = $parser->parse($source) ?? [];
    $valid = true;
    foreach ($finder->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
        $valid = checkClass($label, $class, $finder) && $valid;
    }

    foreach ($finder->findInstanceOf($nodes, Stmt\Function_::class) as $function) {
        $valid = checkCallable($label . '::' . $function->name, $function, $finder) && $valid;
    }

    return $valid;
}

/** @return iterable<string, string> */
function phpSources(string $directory): iterable
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo) {
            continue;
        }

        $path = $file->getPathname();
        if (! $file->isFile() || $file->getExtension() !== 'php' || str_ends_with($path, '.blade.php')) {
            continue;
        }

        $source = file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException("Cannot read $path.");
        }

        yield $path => $source;
    }
}

$root = dirname(__DIR__);
$paths = ['module', 'src', 'tests', 'scripts'];
if (isset($argv[1])) {
    $root = realpath($argv[1]);
    if ($root === false || ! is_dir($root)) {
        fwrite(STDERR, "Source directory does not exist.\n");
        exit(2);
    }

    $paths = [''];
}

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$valid = true;

try {
    foreach ($paths as $path) {
        if (! is_dir("$root/$path")) {
            continue;
        }

        foreach (phpSources("$root/$path") as $filename => $source) {
            $label = ltrim(substr($filename, strlen($root) + 1), '/');
            $valid = checkFile($label, $source, $parser, $finder) && $valid;
        }
    }
} catch (RuntimeException | PhpParser\Error $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(2);
}

exit($valid ? 0 : 1);
