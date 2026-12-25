<?php

declare(strict_types=1);

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

$loader = require __DIR__ . '/vendor/autoload.php';
$signatures = __DIR__ . '/stubs/bookstack.php';
$source = file_get_contents($signatures);
if ($source === false) {
    throw new RuntimeException('Cannot read the BookStack host signatures.');
}

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$names = new NodeTraverser(new NameResolver());
$classes = (new NodeFinder())->findInstanceOf($names->traverse($parser->parse($source) ?? []), ClassLike::class);
$classMap = [];
foreach ($classes as $class) {
    if (isset($class->namespacedName)) {
        $classMap[$class->namespacedName->toString()] = $signatures;
    }
}

$loader->addClassMap($classMap);

return (new Configuration())->addPathToScan($signatures, true);
