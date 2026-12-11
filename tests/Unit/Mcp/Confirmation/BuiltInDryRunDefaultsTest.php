<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\Confirmation\DryRunContract;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Tool\OrderLineTools;
use PHPUnit\Framework\TestCase;

/**
 * Every built-in write that offers a dry run says, as a JSON Schema boolean default, what a call
 * without dry_run does: McpServer reads only that to decide whether the write needs its token.
 *
 * The providers of classes/Tool are registered as McpServerFactory::buildRegistry() does, without
 * the PrestaShop core: those whose create() needs the core are built without their constructor,
 * since only their schemas are read here.
 */
final class BuiltInDryRunDefaultsTest extends TestCase
{
    /** create() reads core constants: built without constructor. */
    private const WITHOUT_CREATE = ['SeoTools', 'SeoPageTools'];

    public function testEveryBuiltInWriteWithDryRun_DeclaresABooleanDefault(): void
    {
        $registry = self::builtInRegistry();
        $withDryRun = array_filter($registry->all(), [DryRunContract::class, 'applies']);

        $missing = array_map(
            static fn (ToolDefinition $tool): string => $tool->name,
            array_filter($withDryRun, static fn (ToolDefinition $tool): bool => !is_bool($tool->properties[DryRunContract::ARGUMENT]['default'] ?? null))
        );
        self::assertSame([], array_values($missing), 'dry_run without a boolean JSON Schema default');
        // The catalog of docs/index.html counts 60 tools with dry_run: none of them was left out here.
        self::assertCount(60, $withDryRun);
    }

    private static function builtInRegistry(): ToolRegistry
    {
        $registry = new ToolRegistry();
        foreach (glob(dirname(__DIR__, 4) . '/classes/Tool/*Tools.php') ?: [] as $file) {
            $short = basename($file, '.php');
            $class = 'Mintfull\\MintyMcpServer\\Tool\\' . $short;
            $reflection = new \ReflectionClass($class);
            if (!$reflection->implementsInterface(ToolProviderInterface::class)) {
                continue;
            }
            $provider = $reflection->hasMethod('create') && !in_array($short, self::WITHOUT_CREATE, true)
                ? $class::create(new \Db(), new ModuleLogger(), $registry)
                : $reflection->newInstanceWithoutConstructor();
            if ($provider instanceof OrderLineTools) {
                // Only offered on PrestaShop 8.1 to 9.1: read them whatever the version.
                $provider = $provider->forNameReservation();
            }
            \assert($provider instanceof ToolProviderInterface);
            foreach ($provider->getTools() as $tool) {
                $registry->add($tool);
            }
        }

        return $registry;
    }
}
