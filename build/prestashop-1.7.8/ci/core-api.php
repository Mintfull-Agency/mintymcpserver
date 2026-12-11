<?php
/*
 * Run inside the test shop (as www-data, from its root): php core-api.php <module dir>
 *
 * Lists the core classes and static methods the build calls that this PrestaShop does not have:
 * a class or method added in PrestaShop 8 or 9 is only seen at run time, by the tool or screen
 * that reaches it. Comments are skipped (tokenizer); only names outside the module's namespace are
 * checked: fully qualified ones (\Configuration::get) and those imported with "use".
 */
define('_PS_ADMIN_DIR_', getcwd() . '/admin-dev');
require getcwd() . '/config/config.inc.php';

// Missing on PrestaShop 1.7.8 on purpose: the sources check that they exist before using them.
const GUARDED = [
    'OrderReturn::setCancelledStatus' => 'CoreFeatures::merchandiseReturnCancellation()',
    'PrestaShop\PrestaShop\Core\Image\ImageFormatConfiguration' => 'ThumbnailGenerator',
    'PrestaShop\PrestaShop\Core\Module\ModuleOverrideChecker' => 'ModuleSwitcher',
    'PrestaShop\PrestaShop\Core\Module\Parser\ModuleParser' => 'ModuleFiles',
    'PrestaShop\PrestaShop\Core\Util\CacheClearLocker' => 'CacheClearer',
    // Imported for the PHP attributes of PrestaShop 9, which Rector removes: an unused import loads nothing.
    'PrestaShopBundle\Security\Attribute\AdminSecurity' => 'import only',
    'PrestaShopBundle\Security\Attribute\DemoRestricted' => 'import only',
];

$dir = rtrim($argv[1] ?? '', '/');
$missing = [];
$files = new AppendIterator();
foreach (['classes', 'controllers', 'upgrade'] as $sub) {
    if (is_dir($dir . '/' . $sub)) {
        $files->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/' . $sub, FilesystemIterator::SKIP_DOTS)));
    }
}
$files->append(new ArrayIterator([new SplFileInfo($dir . '/mintymcpserver.php')]));
foreach ($files as $file) {
    if ('php' !== $file->getExtension()) {
        continue;
    }
    $tokens = array_values(array_filter(token_get_all(file_get_contents($file->getPathname())), static function ($t) {
        return !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }));
    $imports = [];
    $inClass = false;
    $count = count($tokens);
    for ($i = 0; $i < $count; ++$i) {
        $t = $tokens[$i];
        if (is_array($t) && in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT], true)) {
            $inClass = true;
        }
        // Top-level "use A\B;" or "use A\B as C;"
        if (!$inClass && is_array($t) && T_USE === $t[0]) {
            [$name, $i] = readName($tokens, $i + 1);
            if ('' === $name) {
                continue; // use function / use const
            }
            $alias = substr($name, strrpos('\\' . $name, '\\'));
            if (is_array($tokens[$i]) && T_AS === $tokens[$i][0]) {
                $alias = $tokens[$i + 1][1];
            }
            $imports[strtolower($alias)] = $name;
            continue;
        }
        if (!is_array($t) || !in_array($t[0], [T_STRING, T_NS_SEPARATOR], true)) {
            continue;
        }
        $prev = $tokens[$i - 1] ?? null;
        if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_NAMESPACE, T_NEW], true)) {
            [, $i] = readName($tokens, $i);
            --$i;
            continue;
        }
        [$name, $j] = readName($tokens, $i);
        $i = $j - 1;
        $class = resolve($name, $imports);
        if (null === $class) {
            continue;
        }
        $next = $tokens[$j] ?? null;
        if (is_array($next) && T_DOUBLE_COLON === $next[0] && is_array($tokens[$j + 1] ?? null) && T_STRING === $tokens[$j + 1][0] && '(' === ($tokens[$j + 2] ?? null)) {
            $method = $tokens[$j + 1][1];
            if (exists($class) && !method_exists($class, $method)) {
                $missing[$class . '::' . $method][] = relative($file->getPathname(), $dir);
            }
        }
    }
    foreach ($imports as $class) {
        if (0 !== strpos($class, 'Mintfull\\') && !exists($class)) {
            $missing[$class][] = relative($file->getPathname(), $dir);
        }
    }
}

$failed = false;
ksort($missing);
foreach ($missing as $what => $where) {
    if (isset(GUARDED[$what])) {
        echo "guarded: $what (" . GUARDED[$what] . ")\n";
        continue;
    }
    echo "MISSING: $what, in " . implode(', ', array_unique($where)) . "\n";
    $failed = true;
}
echo $failed ? "Core API check failed\n" : "Core API check passed\n";
exit($failed ? 1 : 0);

/**
 * @return array{string, int} the name and the index after it
 */
function readName(array $tokens, int $i): array
{
    $name = '';
    while (is_array($tokens[$i] ?? null) && in_array($tokens[$i][0], [T_STRING, T_NS_SEPARATOR], true)) {
        $name .= $tokens[$i][1];
        ++$i;
    }

    return [$name, $i];
}

function resolve(string $name, array $imports): ?string
{
    if ('' === $name) {
        return null;
    }
    if ('\\' === $name[0]) {
        $class = ltrim($name, '\\');
    } else {
        $first = strtolower(explode('\\', $name)[0]);
        if (!isset($imports[$first])) {
            return null; // the module's own namespace, or a keyword / function / constant
        }
        $class = $imports[$first] . substr($name, strlen($first));
    }

    return 0 === strpos($class, 'Mintfull\\') ? null : $class;
}

function exists(string $class): bool
{
    return class_exists($class) || interface_exists($class) || trait_exists($class);
}

function relative(string $path, string $dir): string
{
    return substr($path, strlen($dir) + 1);
}
