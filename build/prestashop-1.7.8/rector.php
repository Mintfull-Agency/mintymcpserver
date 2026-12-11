<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Renaming\Rector\ConstFetch\RenameConstantRector;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Renaming\Rector\Name\RenameClassRector;
use Rector\Renaming\ValueObject\MethodCallRename;
use Rector\Set\ValueObject\DowngradeLevelSetList;

$dir = (string) getenv('M178');
$renames = require __DIR__ . '/renames.php';

return RectorConfig::configure()
    ->withPaths([$dir . '/classes', $dir . '/controllers', $dir . '/mintymcpserver.php', $dir . '/upgrade', $dir . '/sql'])
    ->withSkip(['*/index.php'])
    ->withSets([DowngradeLevelSetList::DOWN_TO_PHP_74])
    ->withConfiguredRule(RenameClassRector::class, $renames['classes'])
    ->withConfiguredRule(RenameConstantRector::class, $renames['constants'])
    ->withConfiguredRule(RenameMethodRector::class, array_map(
        static fn (array $m): MethodCallRename => new MethodCallRename(...$m),
        $renames['methods']
    ))
    ->withParallel(300, 4, 20);
