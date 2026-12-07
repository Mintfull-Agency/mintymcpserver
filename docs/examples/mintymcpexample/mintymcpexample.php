<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

// Plain classes, no dependency on mintymcpserver: safe to load with the module.
require_once __DIR__ . '/classes/BannerSettings.php';
require_once __DIR__ . '/classes/OrderCounter.php';

use Mintfull\MintyMcpServer\Security\ExtensionRight;
use MintyMcpExample\BannerSettings;
use MintyMcpExample\ExampleTools;
use MintyMcpExample\OrderCounter;

/**
 * Example of a module that extends Minty MCP Server: one right of its own, two tools and a prompt.
 *
 * Nothing here runs unless mintymcpserver calls the two hooks, so the module installs and works
 * (its back-office page) without it. See docs/EXTENDING.md in mintymcpserver.
 */
class MintyMcpExample extends Module
{
    public const ADMIN_TAB = 'AdminMintyMcpExample';
    public const RIGHT_BANNER_UPDATE = 'mintymcpexample.banner.update';

    /** Major version of the Minty MCP Server extension contract this module is written for. */
    private const SUPPORTED_API_MAJOR = '1';

    public function __construct()
    {
        $this->name = 'mintymcpexample';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Mintfull Agency';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName = $this->trans('Minty MCP example', [], 'Modules.Mintymcpexample.Admin');
        $this->description = $this->trans('Adds a shop banner that an AI assistant can read and change through Minty MCP Server.', [], 'Modules.Mintymcpexample.Admin');

        // The tab the right is bound to: its "update" permission (Advanced Parameters > Team > Permissions)
        // decides which employees may let an AI assistant change the banner.
        $this->tabs = [
            [
                'class_name' => self::ADMIN_TAB,
                'visible' => true,
                'name' => ['en' => 'Shop banner', 'fr' => 'Bandeau boutique'],
                'parent_class_name' => 'AdminAdvancedParameters',
            ],
        ];
    }

    public function install(): bool
    {
        return parent::install()
            && $this->registerHook('actionMintyMcpServerRegisterRights')
            && $this->registerHook('actionMintyMcpServerRegisterTools');
    }

    public function uninstall(): bool
    {
        return BannerSettings::uninstall() && parent::uninstall();
    }

    /**
     * Declares the rights of this module. Runs before the tools hook.
     *
     * @param array{rights: \Mintfull\MintyMcpServer\Security\RightRegistrar, api_version: string} $params
     */
    public function hookActionMintyMcpServerRegisterRights(array $params): void
    {
        if (!self::supports($params['api_version'] ?? '')) {
            return;
        }

        $params['rights']->register(self::bannerUpdateRight());
    }

    /**
     * Adds the tools and prompts of this module.
     *
     * @param array{registry: \Mintfull\MintyMcpServer\Mcp\ToolRegistry, api_version: string} $params
     */
    public function hookActionMintyMcpServerRegisterTools(array $params): void
    {
        if (!self::supports($params['api_version'] ?? '')) {
            return;
        }

        // Loaded here only: it implements interfaces of mintymcpserver, present when this hook runs.
        require_once __DIR__ . '/classes/ExampleTools.php';

        $params['registry']->addProvider(new ExampleTools(new OrderCounter(Db::getInstance()), new BannerSettings(), self::bannerUpdateRight()));
    }

    /**
     * The same definition is used in both hooks: the server compares rights by identifier.
     */
    public static function bannerUpdateRight(): ExtensionRight
    {
        return new ExtensionRight(
            self::RIGHT_BANNER_UPDATE,
            self::ADMIN_TAB,
            'update',
            'Change the shop banner message',
            'Minty MCP example'
        );
    }

    private static function supports(string $apiVersion): bool
    {
        return strtok($apiVersion, '.') === self::SUPPORTED_API_MAJOR;
    }
}
