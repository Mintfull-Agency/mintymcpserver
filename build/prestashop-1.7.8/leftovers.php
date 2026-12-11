<?php

declare(strict_types=1);

/*
 * Run by build.sh after Rector (PHP 8 tokenizer): checks that no name of renames.php is left in the
 * build, i.e. that Rector renamed every use of it (a type it could not infer, a form it does not
 * handle would leave one). Rector renames the uses of a class but keeps its "use" import, now dead:
 * those imports are removed here. Comments are not looked at.
 *
 *   php leftovers.php <build dir>
 */
$renames = require __DIR__ . '/renames.php';
$oldClasses = array_map('strtolower', array_keys($renames['classes']));
$oldConstants = array_keys($renames['constants']);
$oldMethods = array_map('strtolower', array_column($renames['methods'], 1));
$dir = rtrim($argv[1] ?? '', '/');
$left = [];
$cleaned = 0;

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = $file->getPathname();
    if ('php' !== $file->getExtension() || false !== strpos($path, '/vendor/')) {
        continue;
    }
    $code = file_get_contents($path);
    $rel = substr($path, strlen($dir) + 1);

    // Top-level imports of a renamed class: "use Old\Name;" or "use Old\Name as Alias;".
    $deadImports = [];
    if (preg_match_all('/^use\s+\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;\R/mi', $code, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $class = $match[1];
            $alias = $match[2] ?? '';
            if (in_array(strtolower($class), $oldClasses, true)) {
                $deadImports[strtolower('' !== $alias ? $alias : substr($class, strrpos($class, '\\') + 1))] = $match[0];
            }
        }
    }
    $body = str_replace(array_values($deadImports), '', $code);

    $tokens = array_values(array_filter(token_get_all($body), static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $t) {
        if (!is_array($t)) {
            continue;
        }
        $prev = $tokens[$i - 1] ?? null;
        $prevKind = is_array($prev) ? $prev[0] : null;
        $afterArrow = in_array($prevKind, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
        $afterColons = T_DOUBLE_COLON === $prevKind;
        $name = strtolower(ltrim($t[1], '\\'));
        if (in_array($t[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && in_array($name, $oldClasses, true)) {
            $left[] = "$rel: {$t[1]}";
        } elseif (T_STRING === $t[0] && !$afterArrow && !$afterColons && isset($deadImports[$name])) {
            $left[] = "$rel: {$t[1]} (imported " . trim($deadImports[$name]) . ')';
        } elseif (T_STRING === $t[0] && !$afterArrow && !$afterColons && in_array($t[1], $oldConstants, true)) {
            $left[] = "$rel: {$t[1]}";
        } elseif (T_STRING === $t[0] && $afterArrow && in_array($name, $oldMethods, true)) {
            $left[] = "$rel: ->{$t[1]}()";
        }
    }
    if ($body !== $code) {
        file_put_contents($path, $body);
        $cleaned += count($deadImports);
    }
}

if ([] !== $left) {
    fwrite(STDERR, "Not renamed by Rector (see renames.php):\n- " . implode("\n- ", array_unique($left)) . "\n");
    exit(1);
}
echo "renames.php: no old name left, $cleaned dead import(s) removed\n";
