<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolOutput;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\RightInterface;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\Json;

/**
 * Turns a tool declared with an attribute into a ToolDefinition: same checks, audit, rate
 * limiting and history as a built-in tool. The handler binds the arguments to the method's
 * parameters by name, converts them to the declared PHP types, and translates the answer.
 *
 * @internal
 */
final class AttributeToolAdapter
{
    /**
     * Meta key: true logs the argument values in the audit log. By default only their names are kept,
     * as for any tool whose arguments may hold personal data (an e-mail to search for...).
     */
    public const META_LOG_ARGUMENTS = 'minty/log_arguments';

    /**
     * Meta key: false keeps a write tool out of the history, true forces it in (see History\UndoPolicy).
     */
    public const META_UNDOABLE = 'minty/undoable';

    /**
     * @param list<RightInterface> $alsoRequires rights required on top of $right
     */
    public static function definition(AttributeTool $tool, RightInterface $right, array $alsoRequires = []): ToolDefinition
    {
        $logArguments = $tool->meta[self::META_LOG_ARGUMENTS] ?? false;
        $undoable = $tool->meta[self::META_UNDOABLE] ?? null;
        if (!is_bool($logArguments) || (null !== $undoable && !is_bool($undoable))) {
            throw new \InvalidArgumentException(sprintf('the meta keys "%s" and "%s" take a boolean', self::META_LOG_ARGUMENTS, self::META_UNDOABLE));
        }

        return new ToolDefinition(
            $tool->name,
            $tool->title,
            $tool->description,
            $tool->properties,
            $tool->required,
            $right,
            static fn (Args $args, AuthContext $context): array|ToolOutput => self::call($tool, $args, $context),
            readOnly: $tool->readOnly,
            destructive: $tool->destructive,
            idempotent: $tool->idempotent,
            logArguments: $logArguments,
            undoable: $undoable,
            alsoRequires: $alsoRequires,
            openWorld: $tool->openWorld,
        );
    }

    /**
     * @return array<string, mixed>|ToolOutput
     */
    public static function call(AttributeTool $tool, Args $args, AuthContext $context): array|ToolOutput
    {
        $values = $args->all();
        foreach ($tool->required as $name) {
            // A required nullable argument may be null: only a missing key is refused here.
            if (!array_key_exists($name, $values)) {
                throw new InvalidArgumentsException(sprintf('Argument "%s" is required.', $name), null, [$name => 'required']);
            }
        }

        $method = new \ReflectionMethod($tool->class, $tool->method);
        $bound = [];
        foreach ($method->getParameters() as $parameter) {
            $name = $parameter->getName();
            if (AttributeReader::isContextParameter($parameter)) {
                $bound[$name] = $context;
                continue;
            }
            $value = $values[$name] ?? null;
            if (!array_key_exists($name, $values) || (null === $value && !$parameter->allowsNull())) {
                if ($parameter->isOptional()) {
                    continue;
                }
                throw new InvalidArgumentsException(sprintf('Argument "%s" is required.', $name), null, [$name => 'required']);
            }
            $bound[$name] = self::convert($parameter, $value);
            $schema = $tool->properties[$name] ?? null;
            if (is_array($schema)) {
                SchemaConstraints::check($name, $schema, $bound[$name]);
            }
        }

        $instance = $method->isStatic() ? null : new $tool->class();
        try {
            $result = $method->invokeArgs($instance, $bound);
        } catch (\Throwable $e) {
            if (self::isToolCallError($e)) {
                throw new ToolException('' === $e->getMessage() ? sprintf('"%s" refused the call.', $tool->name) : $e->getMessage());
            }
            throw $e;
        }

        return self::output($tool, $result);
    }

    /**
     * Converts a JSON value to the parameter's type, as leniently as Args: "12" for an int, "true" for a bool.
     */
    private static function convert(\ReflectionParameter $parameter, mixed $value): mixed
    {
        $types = AttributeReader::typeNames($parameter);
        if ([] === $types || null === $value) {
            return $value;
        }

        // A value that already has one of the types keeps it: 42 sent to int|string stays an int,
        // whichever order reflection lists the types in.
        foreach ($types as $type) {
            if (self::hasExactType($type, $value)) {
                return $value;
            }
        }
        foreach ($types as $type) {
            $converted = self::convertTo($type, $value);
            if (null !== $converted) {
                return $converted[0];
            }
        }

        throw new InvalidArgumentsException(
            sprintf('Argument "%s" must be of type %s.', $parameter->getName(), implode(' or ', array_map(self::jsonTypeName(...), $types))),
            null,
            [$parameter->getName() => 'invalid type']
        );
    }

    /**
     * @return array{0: mixed}|null the converted value, null when it does not fit the type
     */
    private static function convertTo(string $type, mixed $value): ?array
    {
        switch ($type) {
            case 'int':
                if (is_int($value)) {
                    return [$value];
                }
                if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX) {
                    return [(int) $value];
                }
                if (is_string($value) && 1 === preg_match('/^-?\d{1,18}$/', trim($value))) {
                    return [(int) trim($value)];
                }

                return null;
            case 'float':
                if (is_int($value) || is_float($value)) {
                    return [(float) $value];
                }

                return is_string($value) && is_numeric(trim($value)) ? [(float) trim($value)] : null;
            case 'string':
                return is_string($value) ? [$value] : (is_int($value) || is_float($value) ? [(string) $value] : null);
            case 'bool':
            case 'true':
            case 'false':
                $bool = match (true) {
                    is_bool($value) => $value,
                    'true' === $value, '1' === $value, 1 === $value => true,
                    'false' === $value, '0' === $value, 0 === $value => false,
                    default => null,
                };
                if (null === $bool || ('true' === $type && !$bool) || ('false' === $type && $bool)) {
                    return null;
                }

                return [$bool];
            case 'array':
            case 'iterable':
                return is_array($value) ? [$value] : null;
            case 'object':
            case \stdClass::class:
                return is_array($value) && ([] === $value || !array_is_list($value)) ? [(object) $value] : null;
        }

        if (enum_exists($type) && is_subclass_of($type, \BackedEnum::class)) {
            // tryFrom() takes the backing type only: under strict_types, "1" for an int enum is a TypeError.
            $backing = (string) (new \ReflectionEnum($type))->getBackingType();
            $converted = self::convertTo('int' === $backing ? 'int' : 'string', $value);
            if (null === $converted) {
                return null;
            }
            /** @var int|string $backingValue converted to the backing type above */
            $backingValue = $converted[0];
            $case = $type::tryFrom($backingValue);

            return null === $case ? null : [$case];
        }

        return null;
    }

    private static function hasExactType(string $type, mixed $value): bool
    {
        return match ($type) {
            'int' => is_int($value),
            'float' => is_float($value),
            'string' => is_string($value),
            'bool' => is_bool($value),
            'true' => true === $value,
            'false' => false === $value,
            'array', 'iterable' => is_array($value),
            default => false,
        };
    }

    private static function jsonTypeName(string $type): string
    {
        return match ($type) {
            'int' => 'integer',
            'float' => 'number',
            'bool', 'true', 'false' => 'boolean',
            'iterable' => 'array',
            'stdClass' => 'object',
            default => enum_exists($type) ? 'one of the allowed values' : $type,
        };
    }

    /**
     * The SDK and ps_mcp_server tools throw a ToolCallException (PsMcpToolCallException...) for an
     * error the client must see: its message is returned as is, any other exception is internal.
     */
    private static function isToolCallError(\Throwable $e): bool
    {
        for ($class = get_class($e); false !== $class; $class = get_parent_class($class)) {
            if (str_ends_with($class, 'ToolCallException')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|ToolOutput
     */
    private static function output(AttributeTool $tool, mixed $result): array|ToolOutput
    {
        if ($result instanceof ToolOutput) {
            return $result;
        }
        if (is_object($result) && str_ends_with(get_class($result), 'CallToolResult')) {
            $result = self::callToolResult($tool, $result);
        }
        // Any object as the SDK sends it (json_encode()): a DTO with public properties included.
        // Checked before anything else would fail: the tool has already run, a write may be saved.
        if (is_object($result) || is_array($result)) {
            $result = json_decode(Json::encode($result), true, 512, JSON_THROW_ON_ERROR);
        }

        if (null === $result || is_scalar($result) || (is_array($result) && array_is_list($result) && [] !== $result)) {
            return ['result' => $result];
        }
        if (is_array($result)) {
            /** @var array<string, mixed> $result keys are sent as JSON object keys */
            return $result;
        }

        throw new \UnexpectedValueException(sprintf('The MCP tool %s::%s returned %s, which cannot be sent as JSON.', $tool->class, $tool->method, get_debug_type($result)));
    }

    /**
     * The SDK's CallToolResult: an error result is a refusal for the client (and the audit log),
     * a successful one is answered with its structured content, or its content otherwise.
     */
    private static function callToolResult(AttributeTool $tool, object $result): mixed
    {
        $data = json_decode(Json::encode($result), true, 512, JSON_THROW_ON_ERROR);
        $data = is_array($data) ? $data : [];
        if (true === ($data['isError'] ?? false)) {
            $texts = [];
            foreach (is_array($data['content'] ?? null) ? $data['content'] : [] as $content) {
                if (is_array($content) && is_string($content['text'] ?? null) && '' !== trim($content['text'])) {
                    $texts[] = trim($content['text']);
                }
            }
            throw new ToolException([] === $texts ? sprintf('"%s" refused the call.', $tool->name) : implode("\n", $texts));
        }

        return is_array($data['structuredContent'] ?? null) ? $data['structuredContent'] : ($data['content'] ?? null);
    }
}
