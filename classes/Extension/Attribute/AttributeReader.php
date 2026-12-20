<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

use Mintfull\MintyMcpServer\Security\AuthContext;

/**
 * Reads the tools a class declares with MCP attributes, the way the MCP PHP SDK and
 * ps_mcp_server do: #[McpTool] / #[PsMcpTool] on a public method (or on an invokable class),
 * #[Schema] / #[PsMcpSchema] on the method or on its parameters.
 *
 * The attributes are recognised by their short name in an "mcp" namespace and are never
 * instantiated, so neither the SDK nor ps_mcp_server needs to be installed: only their
 * arguments are read. The value objects those arguments build (ToolAnnotations, Icon...) are
 * replaced by AttributeValue when their class is missing.
 *
 * @internal
 */
final class AttributeReader
{
    /** Short names, in lower case, of the attributes that declare a tool. */
    private const TOOL_ATTRIBUTES = ['mcptool', 'psmcptool'];

    /** Short names, in lower case, of the attributes that describe the arguments. */
    private const SCHEMA_ATTRIBUTES = ['schema', 'psmcpschema'];

    /** Short names, in lower case, of the value objects built inside the attributes. */
    private const VALUE_CLASSES = ['toolannotations', 'psmcptoolannotations', 'icon', 'psmcpicon'];

    /** Constructor order of McpTool in the MCP PHP SDK (and ps_mcp_server), for positional arguments. */
    private const SDK_TOOL_ARGUMENTS = ['name', 'title', 'description', 'annotations', 'icons', 'meta', 'outputSchema'];

    /** Constructor order of McpTool in php-mcp/server. */
    private const PHP_MCP_TOOL_ARGUMENTS = ['name', 'description', 'annotations'];

    /** Constructor order of Schema (the first arguments, the only ones written positionally in practice). */
    private const SCHEMA_ARGUMENTS = ['definition', 'type', 'description', 'enum', 'format', 'minLength', 'maxLength', 'pattern'];

    /** Constructor order of ToolAnnotations. */
    private const ANNOTATION_ARGUMENTS = ['title', 'readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'];

    private const JSON_TYPES = [
        'int' => 'integer',
        'float' => 'number',
        'string' => 'string',
        'bool' => 'boolean',
        'true' => 'boolean',
        'false' => 'boolean',
        'array' => 'array',
        'iterable' => 'array',
    ];

    /**
     * @param class-string $class
     * @param \Closure(string): void $onError receives why a tool of the class is skipped
     *
     * @return list<AttributeTool>
     */
    public function read(string $class, string $module, \Closure $onError): array
    {
        self::loadPsMcpServerClasses();
        $fallback = static function (string $missing): void {
            if (in_array(self::shortName($missing), self::VALUE_CLASSES, true) && self::isMcpName($missing)) {
                class_alias(AttributeValue::class, $missing);
            }
        };
        // Appended last: a library installed on the shop always provides its own classes first.
        spl_autoload_register($fallback);
        try {
            return $this->readClass(new \ReflectionClass($class), $module, $onError);
        } finally {
            spl_autoload_unregister($fallback);
        }
    }

    /**
     * The fallback alias lasts until the end of the request: when ps_mcp_server is there, its own
     * annotation classes must be found first, even if PrestaShop has not built the module yet
     * (list of modules read from the cache). Otherwise its code, run later in the same request,
     * would get an AttributeValue instead of them.
     */
    private static function loadPsMcpServerClasses(): void
    {
        static $loaded = false;
        if ($loaded || !defined('_PS_MODULE_DIR_') || !class_exists('Module')) {
            return;
        }
        $loaded = true;
        // A disabled or uninstalled module left on the disk is not loaded, as PrestaShop does.
        if (!\Module::isEnabled('ps_mcp_server')) {
            return;
        }
        // realpath(): false when the module is not there.
        $autoload = realpath(rtrim((string) constant('_PS_MODULE_DIR_'), '/') . '/ps_mcp_server/vendor/autoload.php');
        if (false !== $autoload && is_file($autoload)) {
            require_once $autoload;
        }
    }

    /**
     * Whether a source file may declare MCP tools: a cheap filter before parsing it.
     */
    public static function mayDeclareTools(string $code): bool
    {
        return false !== stripos($code, 'McpTool');
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param \Closure(string): void $onError
     *
     * @return list<AttributeTool>
     */
    private function readClass(\ReflectionClass $class, string $module, \Closure $onError): array
    {
        if (!$class->isInstantiable() && !$this->hasStaticTool($class)) {
            return [];
        }

        $tools = [];
        $classAttribute = self::first($class->getAttributes(), self::TOOL_ATTRIBUTES);
        if (null !== $classAttribute) {
            $tool = $this->tool($class, '__invoke', $classAttribute, $module, $onError, $class->getShortName());
            if (null !== $tool) {
                $tools[] = $tool;
            }
        }

        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $attribute = self::first($method->getAttributes(), self::TOOL_ATTRIBUTES);
            // __invoke() already published by the class attribute: once is enough.
            if (null === $attribute || (null !== $classAttribute && '__invoke' === $method->getName())) {
                continue;
            }
            $tool = $this->tool($class, $method->getName(), $attribute, $module, $onError, $method->getName());
            if (null !== $tool) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    private function hasStaticTool(\ReflectionClass $class): bool
    {
        if ($class->isInterface() || $class->isTrait()) {
            return false;
        }
        foreach ($class->getMethods(\ReflectionMethod::IS_STATIC | \ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() && null !== self::first($method->getAttributes(), self::TOOL_ATTRIBUTES)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param \ReflectionAttribute<object> $attribute
     * @param \Closure(string): void $onError
     */
    private function tool(\ReflectionClass $class, string $methodName, \ReflectionAttribute $attribute, string $module, \Closure $onError, string $defaultName): ?AttributeTool
    {
        $where = $class->getName() . '::' . $methodName;
        try {
            if (!$class->hasMethod($methodName)) {
                throw new \InvalidArgumentException('a tool attribute on a class needs an __invoke() method');
            }
            $method = $class->getMethod($methodName);
            if (!$method->isPublic() || $method->isAbstract()) {
                throw new \InvalidArgumentException('the method must be public and not abstract');
            }
            if (!$method->isStatic()) {
                self::assertConstructibleWithoutArguments($class);
            }

            $arguments = self::named($attribute, str_starts_with(ltrim($attribute->getName(), '\\'), 'PhpMcp\\') ? self::PHP_MCP_TOOL_ARGUMENTS : self::SDK_TOOL_ARGUMENTS);
            $annotations = self::annotations($arguments['annotations'] ?? null);
            $rawName = self::optionalString($arguments, 'name') ?? $defaultName;
            $name = self::publishedName($module, $rawName);
            $title = self::optionalString($arguments, 'title') ?? self::optionalString($annotations, 'title') ?? self::humanize($rawName);
            $description = self::optionalString($arguments, 'description') ?? self::summary($method->getDocComment()) ?? $title;
            $meta = $arguments['meta'] ?? [];
            if (!is_array($meta)) {
                throw new \InvalidArgumentException('"meta" must be an array');
            }
            [$properties, $required] = self::inputSchema($method);

            $readOnly = true === ($annotations['readOnlyHint'] ?? null);
            // Defaults of the MCP specification: a tool that does not say it only reads may destroy, and repeat its effect.
            $destructive = !$readOnly && false !== ($annotations['destructiveHint'] ?? null);
            $idempotent = $readOnly ? false !== ($annotations['idempotentHint'] ?? null) : true === ($annotations['idempotentHint'] ?? null);
            // Default of the MCP specification too: a tool that does not say it stays inside the shop may reach outside.
            $openWorld = false !== ($annotations['openWorldHint'] ?? null);

            /** @var class-string $className */
            $className = $class->getName();

            return new AttributeTool($module, $className, $methodName, $name, $title, $description, $properties, $required, $readOnly, $destructive, $idempotent, $meta, $openWorld);
        } catch (\Throwable $e) {
            $onError(sprintf('The MCP tool %s of the module %s is skipped: %s', $where, $module, $e->getMessage()));

            return null;
        }
    }

    /**
     * Arguments of the method as a JSON Schema: inferred from the PHP types and the @param
     * descriptions, completed or replaced by the Schema attributes. A parameter typed
     * AuthContext receives the caller and is not an argument.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
     */
    private static function inputSchema(\ReflectionMethod $method): array
    {
        $methodSchema = [];
        $schemaAttribute = self::first($method->getAttributes(), self::SCHEMA_ATTRIBUTES);
        if (null !== $schemaAttribute) {
            $methodSchema = self::named($schemaAttribute, self::SCHEMA_ARGUMENTS);
        }

        $definition = $methodSchema['definition'] ?? null;
        if (is_array($definition)) {
            $properties = $definition['properties'] ?? [];
            $required = $definition['required'] ?? [];
            if (!is_array($properties) || !is_array($required)) {
                throw new \InvalidArgumentException('the schema "definition" must hold "properties" and "required" as arrays');
            }
            foreach ($properties as $name => $schema) {
                if (is_array($schema)) {
                    $properties[$name] = self::withItems($schema, null);
                }
            }
            /** @var array<string, array<string, mixed>> $properties checked by ToolRegistry */
            /** @var list<string> $required checked by ToolRegistry */
            return [$properties, $required];
        }

        $declaredProperties = $methodSchema['properties'] ?? [];
        if (!is_array($declaredProperties)) {
            throw new \InvalidArgumentException('the schema "properties" must be an array');
        }

        $properties = [];
        $optional = [];
        foreach ($method->getParameters() as $parameter) {
            if (self::isContextParameter($parameter)) {
                continue;
            }
            if ($parameter->isVariadic()) {
                throw new \InvalidArgumentException(sprintf('the variadic parameter $%s cannot be described as an argument', $parameter->getName()));
            }
            self::assertSupportedType($parameter);

            $name = $parameter->getName();
            $schema = self::inferredSchema($parameter, $method->getDocComment());
            $declared = $declaredProperties[$name] ?? [];
            if (is_array($declared)) {
                $schema = array_replace($schema, $declared);
            }
            $parameterAttribute = self::first($parameter->getAttributes(), self::SCHEMA_ATTRIBUTES);
            if (null !== $parameterAttribute) {
                $fields = self::named($parameterAttribute, self::SCHEMA_ARGUMENTS);
                $schema = is_array($fields['definition'] ?? null)
                    ? $fields['definition']
                    : array_replace($schema, array_filter($fields, static fn (mixed $value): bool => null !== $value));
            }
            $properties[$name] = self::withItems($schema, self::parameterItemType($method->getDocComment(), $name));
            if ($parameter->isOptional()) {
                $optional[] = $name;
            }
        }

        $required = $methodSchema['required'] ?? null;
        if (null === $required) {
            $required = array_values(array_diff(array_keys($properties), $optional));
        }
        if (!is_array($required)) {
            throw new \InvalidArgumentException('the schema "required" must be a list of argument names');
        }

        /** @var list<string> $required checked by ToolRegistry */
        return [$properties, $required];
    }

    /**
     * @return array<string, mixed>
     */
    private static function inferredSchema(\ReflectionParameter $parameter, string|false $docComment): array
    {
        $schema = [];
        $jsonTypes = [];
        $enum = null;
        foreach (self::typeNames($parameter) as $type) {
            if (isset(self::JSON_TYPES[$type])) {
                $jsonTypes[] = self::JSON_TYPES[$type];
            } elseif (enum_exists($type) && is_subclass_of($type, \BackedEnum::class)) {
                $cases = $type::cases();
                $enum = array_map(static fn (\BackedEnum $case): int|string => $case->value, $cases);
                $jsonTypes[] = is_int($enum[0] ?? null) ? 'integer' : 'string';
            } elseif ('object' === $type || \stdClass::class === $type) {
                $jsonTypes[] = 'object';
            }
        }
        $jsonTypes = array_values(array_unique($jsonTypes));
        // The SDK's SchemaGenerator publishes an array shape (array{id: int}) as an object.
        if (self::isArrayShape($docComment, $parameter->getName())) {
            $jsonTypes = array_map(static fn (string $type): string => 'array' === $type ? 'object' : $type, $jsonTypes);
        }
        // A required nullable parameter: the client must be told that null is a valid value.
        $nullable = [] !== $jsonTypes && $parameter->allowsNull() && !$parameter->isOptional();
        if ($nullable) {
            $jsonTypes[] = 'null';
            $enum = null === $enum ? null : array_merge($enum, [null]);
        }
        if ([] !== $jsonTypes) {
            $schema['type'] = 1 === count($jsonTypes) ? $jsonTypes[0] : $jsonTypes;
        }
        if (null !== $enum) {
            $schema['enum'] = $enum;
        }

        $description = self::parameterDescription($docComment, $parameter->getName());
        if (null !== $description) {
            $schema['description'] = $description;
        }
        if ($parameter->isDefaultValueAvailable()) {
            $default = $parameter->getDefaultValue();
            if (is_scalar($default) || is_array($default)) {
                $schema['default'] = $default;
            }
        }

        // An empty PHP array would be sent as [] instead of a JSON Schema object.
        return [] === $schema ? ['description' => 'Any JSON value.'] : $schema;
    }

    /**
     * @return list<string> lower-case built-in types, or class names as written
     */
    public static function typeNames(\ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
        $names = [];
        foreach ($types as $single) {
            if ($single instanceof \ReflectionNamedType && 'null' !== $single->getName() && 'mixed' !== $single->getName()) {
                $names[] = $single->isBuiltin() ? strtolower($single->getName()) : $single->getName();
            }
        }

        return $names;
    }

    public static function isContextParameter(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof \ReflectionNamedType && AuthContext::class === ltrim($type->getName(), '\\');
    }

    private static function assertSupportedType(\ReflectionParameter $parameter): void
    {
        if ($parameter->getType() instanceof \ReflectionIntersectionType) {
            throw new \InvalidArgumentException(sprintf('the parameter $%s has an intersection type, which no JSON value can match', $parameter->getName()));
        }
        foreach (self::typeNames($parameter) as $type) {
            if (isset(self::JSON_TYPES[$type]) || 'object' === $type || \stdClass::class === $type) {
                continue;
            }
            if (enum_exists($type) && is_subclass_of($type, \BackedEnum::class)) {
                continue;
            }
            throw new \InvalidArgumentException(sprintf('the parameter $%s is typed %s, which cannot be built from a JSON argument', $parameter->getName(), $type));
        }
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    private static function assertConstructibleWithoutArguments(\ReflectionClass $class): void
    {
        if (!$class->isInstantiable()) {
            throw new \InvalidArgumentException('the class cannot be instantiated: make the method static or the class concrete');
        }
        $constructor = $class->getConstructor();
        if (null !== $constructor && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new \InvalidArgumentException('the class constructor requires arguments: the server can only build it with "new" and no argument');
        }
    }

    /**
     * Arguments of an attribute by name, positional ones mapped with the attribute's constructor
     * when its class is installed, with the library's known order otherwise.
     *
     * @param \ReflectionAttribute<object> $attribute
     * @param list<string> $knownOrder
     *
     * @return array<string, mixed>
     */
    private static function named(\ReflectionAttribute $attribute, array $knownOrder): array
    {
        $arguments = $attribute->getArguments();
        $order = $knownOrder;
        if (array_filter(array_keys($arguments), 'is_int') !== [] && class_exists($attribute->getName())) {
            $constructor = (new \ReflectionClass($attribute->getName()))->getConstructor();
            if (null !== $constructor) {
                $order = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $constructor->getParameters());
            }
        }

        $named = [];
        foreach ($arguments as $key => $value) {
            if (is_int($key)) {
                if (!isset($order[$key])) {
                    throw new \InvalidArgumentException(sprintf('argument #%d of #[%s] must be named', $key + 1, self::shortNameAsWritten($attribute->getName())));
                }
                $key = $order[$key];
            }
            $named[$key] = $value;
        }

        return $named;
    }

    /**
     * @return array<string, mixed>
     */
    private static function annotations(mixed $value): array
    {
        if (null === $value) {
            return [];
        }
        if ($value instanceof AttributeValue) {
            $annotations = [];
            foreach ($value->arguments as $key => $argument) {
                $annotations[is_int($key) ? (self::ANNOTATION_ARGUMENTS[$key] ?? (string) $key) : $key] = $argument;
            }

            return $annotations;
        }
        if (is_object($value)) {
            return get_object_vars($value);
        }
        if (is_array($value)) {
            return array_filter($value, 'is_string', ARRAY_FILTER_USE_KEY);
        }

        throw new \InvalidArgumentException('"annotations" must be a ToolAnnotations object');
    }

    /**
     * "<module>_<name>" in snake case, without repeating a module prefix the name already has.
     */
    public static function publishedName(string $module, string $rawName): string
    {
        $slug = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $rawName));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', $slug), '_');
        $prefix = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($module)), '_');
        if ('' === $slug) {
            throw new \InvalidArgumentException(sprintf('the tool name "%s" has no letter or digit', $rawName));
        }

        $name = $slug === $prefix || str_starts_with($slug, $prefix . '_') ? $slug : $prefix . '_' . $slug;
        if (strlen($name) > 64) {
            throw new \InvalidArgumentException(sprintf('the published name "%s" is longer than 64 characters: shorten the tool name', $name));
        }

        return $name;
    }

    private static function humanize(string $rawName): string
    {
        $words = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', ' ', $rawName)));

        return ucfirst((string) preg_replace('/\s+/', ' ', $words));
    }

    /**
     * First paragraph of a docblock, without its tags.
     */
    private static function summary(string|false $docComment): ?string
    {
        if (false === $docComment) {
            return null;
        }
        $lines = [];
        foreach (self::docLines($docComment) as $line) {
            if ('' === $line || str_starts_with($line, '@')) {
                if ([] !== $lines) {
                    break;
                }
                continue;
            }
            $lines[] = $line;
        }

        return [] === $lines ? null : implode(' ', $lines);
    }

    /**
     * OpenAI clients (ChatGPT, Codex) refuse an array schema without "items", and the whole tool list
     * with it: the item type comes from the @param type (list<int>, string[]...), any value otherwise.
     *
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    private static function withItems(array $schema, ?string $itemType): array
    {
        $type = $schema['type'] ?? null;
        $isArray = 'array' === $type || (is_array($type) && in_array('array', $type, true));
        if (!$isArray || array_key_exists('items', $schema)) {
            return $schema;
        }
        $schema['items'] = null === $itemType ? new \stdClass() : ['type' => $itemType];

        return $schema;
    }

    /**
     * Whether the @param type of the parameter is an array shape. Matched on the whole doc comment,
     * so a shape written over several lines or holding a nested one is found.
     */
    private static function isArrayShape(string|false $docComment, string $parameter): bool
    {
        return false !== $docComment
            && 1 === preg_match('/@param\s+\??array\s*\{[^@]*\}\s+\$' . preg_quote($parameter, '/') . '\b/', $docComment);
    }

    /**
     * JSON type of the items of an array parameter, from its @param type: list<int>, array<string, int>, int[].
     */
    private static function parameterItemType(string|false $docComment, string $parameter): ?string
    {
        if (false === $docComment) {
            return null;
        }
        foreach (self::docLines($docComment) as $line) {
            if (1 !== preg_match('/^@param\s+(.+?)\s+\$' . preg_quote($parameter, '/') . '\b/', $line, $matches)) {
                continue;
            }
            $docType = strtolower(str_replace(' ', '', $matches[1]));
            if (1 === preg_match('/^(?:non-empty-)?(?:list|array)<(?:[a-z-]+,)?([a-z-]+)>$/', $docType, $item)
                || 1 === preg_match('/^([a-z-]+)\[\]$/', $docType, $item)
            ) {
                return match ($item[1]) {
                    'int', 'integer', 'positive-int', 'non-negative-int' => 'integer',
                    'float', 'double' => 'number',
                    'string', 'non-empty-string' => 'string',
                    'bool', 'boolean' => 'boolean',
                    default => null,
                };
            }

            return null;
        }

        return null;
    }

    private static function parameterDescription(string|false $docComment, string $parameter): ?string
    {
        if (false === $docComment) {
            return null;
        }
        foreach (self::docLines($docComment) as $line) {
            // The type may hold spaces: array<int, string>.
            if (1 === preg_match('/^@param\s+(?:.+?\s+)?\$' . preg_quote($parameter, '/') . '\b\s*(.*)$/', $line, $matches) && '' !== trim($matches[1])) {
                return trim($matches[1]);
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function docLines(string $docComment): array
    {
        $lines = preg_split('/\R/', $docComment) ?: [];

        return array_values(array_map(
            static fn (string $line): string => trim((string) preg_replace('#^\s*(/\*\*|\*/|\*)?#', '', (string) preg_replace('#\*/\s*$#', '', $line))),
            $lines
        ));
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function optionalString(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('"%s" must be a string', $key));
        }

        return '' === trim($value) ? null : trim($value);
    }

    /**
     * @param array<\ReflectionAttribute<object>> $attributes
     * @param list<string> $shortNames
     *
     * @return \ReflectionAttribute<object>|null
     */
    private static function first(array $attributes, array $shortNames): ?\ReflectionAttribute
    {
        foreach ($attributes as $attribute) {
            if (in_array(self::shortName($attribute->getName()), $shortNames, true) && self::isMcpName($attribute->getName())) {
                return $attribute;
            }
        }

        return null;
    }

    private static function shortName(string $class): string
    {
        return strtolower(self::shortNameAsWritten($class));
    }

    private static function shortNameAsWritten(string $class): string
    {
        $position = strrpos($class, '\\');

        return false === $position ? $class : substr($class, $position + 1);
    }

    /**
     * "Schema" or "Icon" alone are too common: the attribute must come from an MCP library.
     */
    private static function isMcpName(string $class): bool
    {
        return false !== stripos($class, 'mcp');
    }
}
