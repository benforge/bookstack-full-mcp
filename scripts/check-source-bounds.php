<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

const MAX_METHOD_LINES = 30;
const MAX_CLASS_LINES = 250;
const MAX_METHOD_COMPLEXITY = 8;
const MAX_CLASS_AVERAGE_COMPLEXITY = 5;

function isDecision(Node $node): bool
{
    return $node instanceof Stmt\If_
        || $node instanceof Stmt\ElseIf_
        || $node instanceof Stmt\For_
        || $node instanceof Stmt\Foreach_
        || $node instanceof Stmt\While_
        || $node instanceof Stmt\Do_
        || $node instanceof Stmt\Catch_
        || ($node instanceof Stmt\Case_ && $node->cond !== null)
        || ($node instanceof Node\MatchArm && $node->conds !== null)
        || $node instanceof Expr\Ternary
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

function checkClass(string $path, Stmt\ClassLike $class, NodeFinder $finder): bool
{
    $valid = checkLength($path, $class, MAX_CLASS_LINES);
    $complexities = [];
    foreach ($class->getMethods() as $method) {
        $label = $path . '::' . $method->name;
        $valid = checkLength($label, $method, MAX_METHOD_LINES) && $valid;
        if ($method->stmts === null) {
            continue;
        }

        $complexity = 1 + count($finder->find($method->stmts, isDecision(...)));
        $complexities[] = $complexity;
        if ($complexity > MAX_METHOD_COMPLEXITY) {
            fwrite(STDERR, sprintf("%s has complexity %d (maximum %d)\n", $label, $complexity, MAX_METHOD_COMPLEXITY));
            $valid = false;
        }
    }

    if ($complexities !== [] && array_sum($complexities) > MAX_CLASS_AVERAGE_COMPLEXITY * count($complexities)) {
        $average = array_sum($complexities) / count($complexities);
        fwrite(STDERR, sprintf("%s has average method complexity %.2f (maximum %d)\n", $path, $average, MAX_CLASS_AVERAGE_COMPLEXITY));

        return false;
    }

    return $valid;
}

$directory = realpath($argv[1] ?? dirname(__DIR__) . '/src');
if ($directory === false || !is_dir($directory)) {
    fwrite(STDERR, "Source directory does not exist.\n");
    exit(2);
}

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
$valid = true;

foreach ($files as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }

    $path = $file->getPathname();
    $source = file_get_contents($path);
    if ($source === false) {
        fwrite(STDERR, "Cannot read $path.\n");
        exit(2);
    }

    $label = substr($path, strlen($directory) + 1);
    foreach ($finder->findInstanceOf($parser->parse($source) ?? [], Stmt\ClassLike::class) as $class) {
        $valid = checkClass($label, $class, $finder) && $valid;
    }
}

exit($valid ? 0 : 1);
