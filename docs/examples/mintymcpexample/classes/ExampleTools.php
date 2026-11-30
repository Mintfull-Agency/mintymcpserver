<?php

declare(strict_types=1);

namespace MintyMcpExample;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * The tools and the prompt this module adds to Minty MCP Server.
 *
 * Thin on purpose: reading and writing live in OrderCounter and BannerSettings.
 */
final class ExampleTools implements ToolProviderInterface, PromptProviderInterface
{
    public function __construct(
        private readonly OrderCounter $orders,
        private readonly BannerSettings $banner,
        private readonly ExtensionRight $bannerUpdate,
    ) {
    }

    public function getTools(): array
    {
        return [
            // Read tool on a built-in right: whoever may read orders may use it.
            new ToolDefinition(
                'example_orders_today',
                'Orders of the day',
                'Number of valid orders placed today on this shop and their revenue excluding tax, in the default currency.',
                [],
                [],
                Capability::ORDERS_READ,
                fn (Args $args, AuthContext $context): array => $this->orders->today($context->idShop)
            ),
            // Write tool on the module's own right, bound to its own back-office tab.
            new ToolDefinition(
                'example_set_banner',
                'Change the shop banner',
                'Replaces the banner message shown on this shop (plain text, 255 characters at most, empty to remove it). '
                . 'dry_run defaults to true and only shows the change: show it to the user and call again with dry_run false once they confirm.',
                [
                    'message' => ['type' => 'string', 'description' => 'New message, plain text.', 'maxLength' => BannerSettings::MAX_LENGTH],
                    'dry_run' => ['type' => 'boolean', 'description' => 'true (default) to preview the change without saving it.'],
                ],
                ['message'],
                $this->bannerUpdate,
                fn (Args $args, AuthContext $context): array => $this->setBanner($args, $context),
                readOnly: false,
                idempotent: true
            ),
        ];
    }

    public function getPrompts(): array
    {
        return [
            new PromptDefinition(
                'example_morning_brief',
                'Morning brief',
                'Today\'s orders in two sentences.',
                [],
                [Capability::ORDERS_READ],
                static fn (array $arguments, AuthContext $context): string => 'Call example_orders_today, then sum up the orders of the day in two short sentences for the shop team.'
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function setBanner(Args $args, AuthContext $context): array
    {
        $message = trim((string) $args->string('message', '', BannerSettings::MAX_LENGTH));
        if ($message !== strip_tags($message) || !\Validate::isCleanHtml($message)) {
            throw new InvalidArgumentsException('The message must be plain text, without HTML.');
        }

        $current = $this->banner->get($context->idShop);
        $result = ['id_shop' => $context->idShop, 'before' => $current, 'after' => $message];
        if ((bool) $args->bool('dry_run', true)) {
            return $result + ['dry_run' => true, 'saved' => false];
        }

        return $result + ['dry_run' => false, 'saved' => $this->banner->save($context->idShop, $message)];
    }
}
