"""Pre-Rector step of the PrestaShop 1.7.8 build: rewrites what Rector cannot downgrade.

- PHP 8.1 enums -> final classes with one shared instance per case (Enum::CASE -> Enum::CASE()),
  keeping ->value, ->name, cases(), from(), tryFrom(), identity (===) and json_encode().
- class constants whose value uses an enum case -> static methods (a call is not a constant expression).
- `?? throw` expressions Rector leaves as they are.
- services.yml: explicit "class:" keys (Symfony 3.4 needs them, or the whole back office fails).
- core differences of PrestaShop 1.7.8: ProductAttribute (named Attribute), array_is_list() (PHP 8.1),
  GdImage types (GD resources on PHP 7), order command constructors and the Symfony 3.4 translator.
- ps_versions_compliancy and composer.json of the build.
- core APIs added in PrestaShop 8: Configuration given-context methods, PrestaShop\\Autoload\\PrestashopAutoload.
Every rewrite checks that it found what it rewrites: a change of form upstream stops the build
instead of leaving the code as it was.
Usage: python3 convert.py <module dir>   (called by build.sh)
"""
import re, sys, pathlib

root = pathlib.Path(sys.argv[1])


def need(found, what):
    if not found:
        sys.exit(f'convert.py: {what}')


def rewrite(text, old, new, where):
    need(old in text, f'{where}: pattern not found: {old[:80]!r}')
    return text.replace(old, new)


files = [p for d in ('classes', 'controllers', 'upgrade') for p in (root / d).rglob('*.php')] + [root / 'mintymcpserver.php']
src = {p: p.read_text() for p in files}

# ---- 1. enums
enums = {}
for p, s in src.items():
    m = re.search(r'^enum (\w+)(?:\s*:\s*(string|int))?((?:\s+implements\s+[\w\\, ]+)?)\s*\{', s, re.M)
    if not m:
        continue
    name, backing, impl = m.group(1), m.group(2), m.group(3)
    cases = re.findall(r'^\s*case (\w+)(?:\s*=\s*([^;]+))?;', s, re.M)
    enums[name] = [c for c, _ in cases]
    methods = {x.lower() for x in re.findall(r'function (\w+)\s*\(', s)}
    clash = [c for c, _ in cases if c.lower() in methods]
    if clash:
        sys.exit(f'{name}: case names clash with methods: {clash}')
    body = s[m.end():]
    body = re.sub(r'^\s*case \w+(?:\s*=\s*[^;]+)?;\n', '', body, flags=re.M)
    values = ',\n'.join(f"        '{c}' => {v if v else repr(c)}" for c, v in cases)
    vtype = 'int' if backing == 'int' else 'string'
    impl = impl.strip()
    impl = (impl + ', \\JsonSerializable') if impl else 'implements \\JsonSerializable'
    gen = f'''final class {name} {impl}
{{
    // Built for PrestaShop 1.7.8 (PHP 7): this was a PHP 8.1 enum.
    private const ENUM_CASES = [
{values},
    ];

    /** @var array<string, self> */
    private static array $enumInstances = [];

    // PHP 7.4 has no readonly: the properties are private, read through __get() and never written
    // from outside (__set() throws), as the enum properties were.
    private string $name;
    private {vtype} $value;

    private function __construct(string $name, {vtype} $value)
    {{
        $this->name = $name;
        $this->value = $value;
    }}

''' + ''.join(f'''    public static function {c}(): self
    {{
        return self::enumInstance('{c}');
    }}

''' for c, _ in cases) + f'''    private static function enumInstance(string $name): self
    {{
        return self::$enumInstances[$name] ??= new self($name, self::ENUM_CASES[$name]);
    }}

    /**
     * @return list<self>
     */
    public static function cases(): array
    {{
        return array_map(static fn (string $name): self => self::enumInstance($name), array_keys(self::ENUM_CASES));
    }}

    public static function tryFrom(string|int|null $value): ?self
    {{
        foreach (self::ENUM_CASES as $name => $caseValue) {{
            if ((string) $caseValue === (string) $value) {{
                return self::enumInstance($name);
            }}
        }}

        return null;
    }}

    public static function from(string|int $value): self
    {{
        return self::tryFrom($value) ?? throw new \\InvalidArgumentException(sprintf('"%s" is not a valid value for {name}.', $value));
    }}

    public function jsonSerialize(): mixed
    {{
        return $this->value;
    }}

    /**
     * @return string|int
     */
    public function __get(string $property)
    {{
        if ('name' === $property || 'value' === $property) {{
            return $this->$property;
        }}
        throw new \\Error(sprintf('Undefined property: {name}::$%s', $property));
    }}

    public function __isset(string $property): bool
    {{
        return 'name' === $property || 'value' === $property;
    }}

    /**
     * @param mixed $value
     */
    public function __set(string $property, $value): void
    {{
        throw new \\Error(sprintf('Cannot modify readonly property {name}::$%s', $property));
    }}
'''
    s = s[:m.start()] + gen + body
    # self::CASE inside the enum
    s = re.sub(r'\b(self|static)::(' + '|'.join(enums[name]) + r')\b(?!\s*\()', r'self::\2()', s)
    src[p] = s

case_ref = re.compile(r'\b(' + '|'.join(enums) + r')::([A-Z][A-Z0-9_]*)\b(?!\s*\()')
def add_call(m):
    return f'{m.group(1)}::{m.group(2)}()' if m.group(2) in enums[m.group(1)] else m.group(0)

for p in src:
    src[p] = case_ref.sub(add_call, src[p])

# ---- 2. constants that now contain calls -> static methods
const_re = re.compile(r'^(\s*)((?:private|protected|public)\s+)?const\s+([A-Z][A-Z0-9_]*)\s*=\s*(.*?);\n', re.M | re.S)
for p, s in src.items():
    moved = []
    def repl(m):
        indent, vis, cname, expr = m.group(1), (m.group(2) or 'public ').strip(), m.group(3), m.group(4)
        if not re.search(r'\b(' + '|'.join(enums) + r')::[A-Z][A-Z0-9_]*\(\)', expr):
            return m.group(0)
        need(expr.lstrip().startswith('['), f'{p.relative_to(root)}: {cname} uses an enum case but is not an array, '
             'and the static method it becomes returns an array: extend convert.py')
        moved.append(cname)
        return f'{indent}{vis} static function {cname}(): array\n{indent}{{\n{indent}    return {expr};\n{indent}}}\n'
    s = const_re.sub(repl, s)
    for c in moved:
        s = re.sub(r'\b(self|static)::' + c + r'\b(?!\s*\()', r'self::' + c + '()', s)
    if moved:
        print(f'{p.relative_to(root)}: constants -> methods: {moved}')
    src[p] = s

# ---- 3. `?? throw` and named arguments that Rector does not rewrite
fixes = {
    # A named argument skips $reader, whose default (new AttributeReader()) Rector cannot fill in.
    'classes/Extension/Attribute/AttributeExtensions.php': [(
        "                static fn (bool $contextShopOnly): array => $scanner->modules($contextShopOnly),\n                log: ",
        "                static fn (bool $contextShopOnly): array => $scanner->modules($contextShopOnly),\n                new AttributeReader(),\n                log: ")],
    'classes/Tool/OrderRefundTools.php': [(
        "(bool) ($args->bool('restock') ?? throw new InvalidArgumentsException(",
        "(bool) self::requiredBool($args->bool('restock'), new InvalidArgumentsException(")],
}
for rel, pairs in fixes.items():
    p = root / rel
    for a, b in pairs:
        src[p] = rewrite(src[p], a, b, rel)
p = root / 'classes/Tool/OrderRefundTools.php'
src[p] = src[p].rstrip()[:-1].rstrip() + '''

    private static function requiredBool(?bool $value, \\Throwable $error): bool
    {
        if (null === $value) {
            throw $error;
        }

        return $value;
    }
}
'''

for p, s in src.items():
    p.write_text(s)
print('enums converted:', {k: len(v) for k, v in enums.items()})

# ---- 4. Symfony 3.4 (PrestaShop 1.7.8): a service named after its class still needs "class:"
svc = root / 'config/admin/services.yml'
lines = svc.read_text().split('\n')
out = []
for line in lines:
    m = re.match(r'^    (Mintfull\\[\w\\]+):\s*(~)?\s*$', line)
    if m:
        out.append(f'    {m.group(1)}:')
        out.append(f'        class: {m.group(1)}')
        continue
    out.append(line)
need(len(out) > len(lines), 'config/admin/services.yml: no service named after its class')
svc.write_text('\n'.join(out))
print('services.yml: class keys added')

# ---- 5. core classes and constants renamed in PrestaShop 8
main = root / 'mintymcpserver.php'
s = main.read_text()
anchor = "require_once __DIR__ . '/vendor/autoload.php';\n"
s = rewrite(s, anchor, anchor + """
// PrestaShop 1.7: ProductAttribute is still named Attribute.
if (!class_exists('ProductAttribute') && class_exists('Attribute')) {
    class_alias('Attribute', 'ProductAttribute');
}

// PrestaShop 1.7: the product image folder is _PS_PROD_IMG_DIR_ (_PS_PRODUCT_IMG_DIR_ from 8.0).
if (!defined('_PS_PRODUCT_IMG_DIR_') && defined('_PS_PROD_IMG_DIR_')) {
    define('_PS_PRODUCT_IMG_DIR_', _PS_PROD_IMG_DIR_);
}
""", 'mintymcpserver.php')
main.write_text(s)
print('mintymcpserver.php: ProductAttribute alias, _PS_PRODUCT_IMG_DIR_')

# ---- 6. PHP 8 runtime APIs Rector leaves: array_is_list() (8.1), GdImage (GD objects are resources on PHP 7)
s = main.read_text()
s = rewrite(s, "// PrestaShop 1.7: ProductAttribute", """if (!function_exists('array_is_list')) {
    function array_is_list(array $array): bool
    {
        return [] === $array || array_keys($array) === range(0, count($array) - 1);
    }
}

// PrestaShop 1.7: ProductAttribute""", 'mintymcpserver.php')
main.write_text(s)
gd = {'parameter types': 0, 'return types': 0, 'instanceof': 0}
for p in [root / 'classes/Catalog/Images/ImageFingerprint.php', root / 'classes/Catalog/Images/ImagePreparer.php']:
    t = p.read_text()
    t, n = re.subn(r'\\GdImage \$', '$', t)
    gd['parameter types'] += n
    t, n = re.subn(r'\): \\GdImage\b', ')', t)
    gd['return types'] += n
    # GD returns a resource on PHP 7, and GdImage does not exist there: the check is false for any image.
    n = t.count('!$image instanceof \\GdImage')
    t = t.replace('!$image instanceof \\GdImage', '!(is_resource($image) || (class_exists(\\GdImage::class, false) && $image instanceof \\GdImage))')
    gd['instanceof'] += n
    need(re.search(r'GdImage \$|: \\GdImage|[!(] *\$\w+ instanceof \\GdImage', t) is None, f'{p.relative_to(root)}: a GdImage type or check is left')
    p.write_text(t)
for kind, n in gd.items():
    need(n, f'Catalog/Images: no GdImage {kind} found')
print('array_is_list polyfill, GdImage types removed')

# ---- 7. order commands of PrestaShop 1.7.8
p = root / 'classes/Order/CoreOrderCommands.php'
t = p.read_text()
for a, b in [
    # The 1.7.8 handlers and refund services take the Symfony 3.4 translator interface.
    ('use Symfony\\Contracts\\Translation\\TranslatorInterface;', 'use Symfony\\Component\\Translation\\TranslatorInterface;'),
    # 1.7.8: OrderProductRemover needs a logger and a translator.
    ('new OrderProductRemover()', 'new OrderProductRemover(new PsrLoggerBridge($this->logger), $this->translator())'),
    # 1.7.8: AddPaymentCommand has no employee argument yet (added in 8.1; the handler reads the context).
    ('new AddPaymentCommand($idOrder, $date, $method, $amount, $idCurrency, $idEmployee, $idOrderInvoice, $transactionId)',
     'new AddPaymentCommand($idOrder, $date, $method, $amount, $idCurrency, $idOrderInvoice, $transactionId)'),
]:
    t = rewrite(t, a, b, 'classes/Order/CoreOrderCommands.php')
p.write_text(t)
shipping = 0
for p in (root / 'classes').rglob('*.php'):
    t = p.read_text()
    if '->getShippingNumber()' in t:
        # 1.7.8 names it getWsShippingNumber() (same lookup: order carrier first).
        shipping += t.count('->getShippingNumber()')
        p.write_text(t.replace('->getShippingNumber()', '->getWsShippingNumber()'))
need(shipping, 'classes: no ->getShippingNumber() call found')
print('order commands patched for 1.7.8')

# ---- 8. versions of the build
s = main.read_text()
s = rewrite(s, "'min' => '8.1.0'", "'min' => '1.7.8.0'", 'mintymcpserver.php')
main.write_text(s)
composer = root / 'composer.json'
t = composer.read_text()
t = rewrite(t, '"php": ">=8.1"', '"php": ">=7.4"', 'composer.json')
t = rewrite(t, '"description": "PrestaShop 8.1+ and 9 module:', '"description": "PrestaShop 1.7.8 build (PHP 7.4) of the module:', 'composer.json')
composer.write_text(t)
print('ps_versions_compliancy min 1.7.8.0, composer.json PHP 7.4')

# ---- 9. core APIs of PrestaShop 8 that 1.7.8 lacks
# Configuration::getIdByNameFromGivenContext() / deleteFromGivenContext() (null = all shops, not the
# context shop), and a resetStaticCache() that also empties the configuration cache.
(root / 'classes/Support/LegacyConfiguration.php').write_text('''<?php

declare(strict_types=1);

namespace Mintfull\\MintyMcpServer\\Support;

/**
 * Built for PrestaShop 1.7.8: the Configuration methods of PrestaShop 8 that the module calls.
 */
final class LegacyConfiguration extends \\Configuration
{
    public static function getIdByNameFromGivenContext(string $key, ?int $idShopGroup, ?int $idShop): int
    {
        // 0, not null: getIdByName() reads null as "the context shop", the 8.0 method as "all shops".
        return (int) \\Configuration::getIdByName($key, (int) $idShopGroup, (int) $idShop);
    }

    public static function deleteFromGivenContext(string $key, ?int $idShopGroup, ?int $idShop): void
    {
        $id = self::getIdByNameFromGivenContext($key, $idShopGroup, $idShop);
        \\Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'configuration` WHERE `id_configuration` = ' . $id);
        \\Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'configuration_lang` WHERE `id_configuration` = ' . $id);
        self::resetStaticCache();
    }

    public static function resetStaticCache()
    {
        parent::resetStaticCache();
        self::$_cache = null;
        self::$_new_cache_shop = null;
        self::$_new_cache_group = null;
        self::$_new_cache_global = null;
        self::$_initialized = false;
    }
}
''')
legacy = {'getIdByNameFromGivenContext(': 0, 'deleteFromGivenContext(': 0, 'resetStaticCache()': 0}
for p in (root / 'classes').rglob('*.php'):
    t = p.read_text()
    for call in legacy:
        n = t.count('\\Configuration::' + call)
        if n:
            legacy[call] += n
            t = t.replace('\\Configuration::' + call, '\\Mintfull\\MintyMcpServer\\Support\\LegacyConfiguration::' + call)
    p.write_text(t)
for call, n in legacy.items():
    need(n, f'classes: no \\Configuration::{call} call found')
# PrestaShop\Autoload\PrestashopAutoload (8.0) is the global PrestaShopAutoload in 1.7.8.
p = root / 'classes/ShopAdmin/CacheClearer.php'
t = p.read_text()
t = rewrite(t, 'use PrestaShop\\Autoload\\PrestashopAutoload;\n', '', 'classes/ShopAdmin/CacheClearer.php')
t = rewrite(t, 'PrestashopAutoload::getInstance()', '\\PrestaShopAutoload::getInstance()', 'classes/ShopAdmin/CacheClearer.php')
p.write_text(t)
print('Configuration given-context methods, PrestaShopAutoload:', legacy)
