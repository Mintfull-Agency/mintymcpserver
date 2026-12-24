<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer;

use Mintfull\MintyMcpServer\Catalog\Images\ImageRemover;
use Mintfull\MintyMcpServer\Catalog\ProductRemover;
use Mintfull\MintyMcpServer\Catalog\ProductTypeSwitch;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\Extension\ExtensionLoader;
use Mintfull\MintyMcpServer\History\ChangeJournal;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\PrestaShopObjects;
use Mintfull\MintyMcpServer\Http\McpHttpHandler;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\Compact\WriteBatch;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmation;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmationRepository;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\ModuleGuard\GuardedToolProvider;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleGuard;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleRequirements;
use Mintfull\MintyMcpServer\ModuleGuard\TableColumnsRepository;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Order\OrderIdempotencyRepository;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockCatalog;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Pricing\PriceReader;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Repository\StatsRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\ClientIpResolver;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\RateLimiter;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\TokenAuthenticator;
use Mintfull\MintyMcpServer\Service\AddressService;
use Mintfull\MintyMcpServer\Service\CartRuleService;
use Mintfull\MintyMcpServer\Service\CategoryService;
use Mintfull\MintyMcpServer\Service\CustomerService;
use Mintfull\MintyMcpServer\Service\OrderService;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use Mintfull\MintyMcpServer\Service\ProductService;
use Mintfull\MintyMcpServer\Service\StatsService;
use Mintfull\MintyMcpServer\Service\TaxRateResolver;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use Mintfull\MintyMcpServer\Stock\StockRepository;
use Mintfull\MintyMcpServer\Stock\StockService;
use Mintfull\MintyMcpServer\Stock\StockWriter;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\AddressTools;
use Mintfull\MintyMcpServer\Tool\CartRuleTools;
use Mintfull\MintyMcpServer\Tool\CatalogFeatureTools;
use Mintfull\MintyMcpServer\Tool\CatalogImageTools;
use Mintfull\MintyMcpServer\Tool\CatalogTextTools;
use Mintfull\MintyMcpServer\Tool\CatalogTools;
use Mintfull\MintyMcpServer\Tool\CategoryTools;
use Mintfull\MintyMcpServer\Tool\CmsTools;
use Mintfull\MintyMcpServer\Tool\CustomerTools;
use Mintfull\MintyMcpServer\Tool\OrderTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksComposeTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksPreviewTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksReadTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksTranslationTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksWriteTools;
use Mintfull\MintyMcpServer\Tool\ProductDuplicateTools;
use Mintfull\MintyMcpServer\Tool\ProductShopTools;
use Mintfull\MintyMcpServer\Tool\ProductTools;
use Mintfull\MintyMcpServer\Tool\ShopTools;
use Mintfull\MintyMcpServer\Tool\StatsTools;
use Mintfull\MintyMcpServer\Tool\TranslationTools;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;

/**
 * Composition root of the MCP endpoint.
 *
 * The endpoint is a legacy front controller: the back-office Symfony container (where
 * config/admin/services.yml lives) is not available there, so the object graph is built here,
 * in one place, instead of being scattered with "new" calls.
 */
final class McpServerFactory
{
    /**
     * Receives $params['registry'] (ToolRegistry) and $params['api_version']: modules add their tools and prompts.
     *
     * @api
     */
    public const HOOK_REGISTER_TOOLS = 'actionMintyMcpServerRegisterTools';

    /**
     * Receives $params['rights'] (RightRegistrar) and $params['api_version']: modules declare their own rights.
     * Runs before the tools hook.
     *
     * @api
     */
    public const HOOK_REGISTER_RIGHTS = 'actionMintyMcpServerRegisterRights';

    /**
     * Version of the extension contract (hooks, ToolDefinition, PromptDefinition, ExtensionRight...), passed to
     * every hook as $params['api_version']. The major number changes only when that contract breaks.
     *
     * @api
     */
    public const EXTENSION_API_VERSION = '1.2';

    /**
     * Receives $params['order'] (\Order), $params['documents'] (Export\OrderDocuments), $params['id_shop'] and
     * $params['api_version'] during orders_export_documents: modules add their own files for the order (since 1.1).
     *
     * @api
     */
    public const HOOK_ORDER_DOCUMENTS = 'actionMintyMcpServerOrderDocuments';

    public static function createHttpHandler(string $serverVersion): McpHttpHandler
    {
        $db = \Db::getInstance();
        $logger = new ModuleLogger();
        $settings = new ModuleSettings();
        $auditLog = new AuditLogRepository($db, $logger);
        $permissionChecker = new EmployeePermissionChecker();
        $accessResolver = new AccessResolver($settings, $permissionChecker);
        $rateLimiter = new RateLimiter($auditLog, $settings);
        $authenticator = new TokenAuthenticator(new TokenRepository($db), $accessResolver, $permissionChecker, $settings);

        $serverFactory = static function (AuthContext $context) use ($db, $auditLog, $rateLimiter, $serverVersion, $logger, $settings): McpServer {
            // Run PrestaShop as the token owner: hooks, logs and object history see the right employee.
            $legacyContext = \Context::getContext();
            $legacyContext->employee = $context->employee;
            $legacyContext->language = new \Language($context->idLang);
            \Shop::setContext(\Shop::CONTEXT_SHOP, $context->idShop);

            return new McpServer(
                self::buildRegistry($db),
                $auditLog,
                $rateLimiter,
                $serverVersion,
                (string) \Configuration::get('PS_SHOP_NAME', null, null, $context->idShop),
                $logger,
                $settings->isCompactToolList($context->idShop),
                new ChangeJournal(new ChangeStore($db), new PrestaShopObjects(), $logger),
                new WriteConfirmation(new WriteConfirmationRepository($db)),
                $settings->requiresWriteConfirmation($context->idShop),
                WriteBatch::timeBudget((int) ini_get('max_execution_time')),
                requestStartedAt: isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null
            );
        };

        return new McpHttpHandler($authenticator, $serverFactory, $auditLog, $settings, $logger, new ChangeStore($db), ExportStore::createDefault());
    }

    /**
     * Client address for allow lists and audit, honouring X-Forwarded-For only behind declared proxies.
     */
    public static function clientIp(): string
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
        $forwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;

        return ClientIpResolver::resolve(
            is_string($remoteAddr) ? $remoteAddr : '',
            is_string($forwardedFor) ? $forwardedFor : null,
            (new ModuleSettings())->trustedProxies()
        );
    }

    public static function buildRegistry(\Db $db): ToolRegistry
    {
        $languages = new LanguageResolver();
        $catalog = new CatalogRepository($db);

        // Rights declared by other modules come first: their tools may require them.
        $registry = new ToolRegistry(RightCatalog::shared());
        $registry->addProvider(new ShopTools($languages, new TranslationGuidelines()));
        $logger = new ModuleLogger();
        // Checks third-party modules (version, tables, columns) before their tools read or write their data.
        $moduleGuard = new ModuleGuard(new ModuleRepository($db), new TableColumnsRepository($db), $logger);
        $stockRepository = new StockRepository($db);
        $stockService = new StockService($stockRepository);
        $priceGuard = PriceGuard::create($db, $logger);
        $registry->addProvider(new ProductTools(new ProductService(
            $catalog,
            $languages,
            new TaxRateResolver(),
            new ProductTypeSwitch($catalog),
            new StockWriter($stockRepository, $stockService, new StockGateway($logger), $logger),
            $stockService,
            $priceGuard,
            new ProductRemover($db, new ImageRemover($db, $logger), $logger),
        ), $languages));
        $registry->addProvider(ProductDuplicateTools::create($db, $logger));
        $customers = new CustomerRepository($db);
        $orders = new OrderRepository($db);
        $registry->addProvider(new CategoryTools(new CategoryService($catalog, $languages), $languages));
        $registry->addProvider(new CustomerTools(new CustomerService($customers), $languages));
        $registry->addProvider(new AddressTools(new AddressService($customers)));
        $registry->addProvider(new OrderTools(new OrderService($orders), new OrderWriteService($orders, $customers, new OrderEditRepository($db), new OrderIdempotencyRepository($db), $logger)));
        $registry->addProvider(new CartRuleTools(
            new CartRuleService(new CartRuleRepository($db), $catalog, $languages, $customers, $priceGuard, new PriceReader(new TaxRateResolver())),
            $languages
        ));
        $registry->addProvider(new StatsTools(new StatsService(new StatsRepository($db))));
        $registry->addProvider(CatalogTools::create($db, $logger));
        $registry->addProvider(ProductShopTools::create($db, $logger));
        $registry->addProvider(CatalogFeatureTools::create($db, $logger));
        $registry->addProvider(CatalogTextTools::create($db, $logger));
        $registry->addProvider(CatalogImageTools::create($db, $logger));
        $registry->addProvider(CmsTools::create($db, $logger));
        $registry->addProvider(TranslationTools::create($db, $logger));
        // PrettyBlocks tools only exist where the module runs on this shop.
        if (BlockCatalog::isAvailable()) {
            $prettyBlocks = ModuleRequirements::prettyBlocks();
            $registry->addProvider(new GuardedToolProvider(PrettyBlocksReadTools::create($db, $logger), $prettyBlocks, $moduleGuard));
            $registry->addProvider(new GuardedToolProvider(PrettyBlocksWriteTools::create($db, $logger), $prettyBlocks, $moduleGuard));
            $registry->addProvider(new GuardedToolProvider(PrettyBlocksComposeTools::create($db, $logger), $prettyBlocks, $moduleGuard));
            $registry->addProvider(new GuardedToolProvider(PrettyBlocksTranslationTools::create($db, $logger), $prettyBlocks, $moduleGuard));
            $registry->addProvider(new GuardedToolProvider(PrettyBlocksPreviewTools::create($db, $logger), $prettyBlocks, $moduleGuard));
        } else {
            // Their names stay built-in: no other module may take them where PrettyBlocks is missing.
            $registry->reserveNamesOf(PrettyBlocksReadTools::create($db, $logger));
            $registry->reserveNamesOf(PrettyBlocksWriteTools::create($db, $logger));
            $registry->reserveNamesOf(PrettyBlocksComposeTools::create($db, $logger));
            $registry->reserveNamesOf(PrettyBlocksTranslationTools::create($db, $logger));
            $registry->reserveNamesOf(PrettyBlocksPreviewTools::create($db, $logger));
        }

        // [providers:orders] (keep this marker: tools of this group are registered below it)
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\OrderEditTools::create($db, $logger));
        $orderLines = \Mintfull\MintyMcpServer\Tool\OrderLineTools::create($db, $logger);
        $registry->addProvider($orderLines);
        if ([] === $orderLines->getTools()) {
            // PrestaShop 9.2+: the line tools are not offered, but their names stay built-in.
            $registry->reserveNamesOf($orderLines->forNameReservation());
        }
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\OrderRefundTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\OrderStatusTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\CarrierTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\MerchandiseReturnTools::create($db, $logger));

        // [providers:customer-service] (keep this marker: tools of this group are registered below it)
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\CustomerServiceTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\CustomerMessageTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\OrderExportTools::create($db, $logger));

        // [providers:catalog-structure] (keep this marker: tools of this group are registered below it)
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\AttributeTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\CombinationTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\FeatureTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\CompanyTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\TaxTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\AttachmentTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\PriceRuleTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\SpecificPriceTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\CustomerGroupTools::create($db, $logger));
        // Product reviews only exist where the productcomments module runs on this shop.
        \Mintfull\MintyMcpServer\Tool\ProductCommentTools::register(
            $registry,
            new GuardedToolProvider(\Mintfull\MintyMcpServer\Tool\ProductCommentTools::create($db, $logger), ModuleRequirements::productComments(), $moduleGuard),
            \Mintfull\MintyMcpServer\ProductComment\ProductCommentsModule::isAvailable()
        );

        // [providers:stock-and-sales] (keep this marker: tools of this group are registered below it)
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\StockTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\SalesInsightTools::create($db, $logger));

        // [providers:seo-aeo] (keep this marker: tools of this group are registered below it)
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\SeoTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\SeoAuditTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\SeoPageTools::create($db, $logger));

        // [providers:shop-admin] (keep this marker: tools of this group are registered below it)
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\ModuleTools::create($db, $logger));
        $registry->addProvider(new GuardedToolProvider(\Mintfull\MintyMcpServer\Tool\MenuTools::create($db, $logger), ModuleRequirements::mainMenu(), $moduleGuard));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\ThemeTools::create($db, $logger));
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\CacheTools::create($db, $logger));

        // [providers:history] (keep this marker: tools of this group are registered below it)
        $registry->addProvider(\Mintfull\MintyMcpServer\Tool\HistoryTools::create($db, $logger, $registry));

        // Extension point for custom integrations: modules call $params['registry']->addProvider(), one module
        // at a time, so that a failing module is logged and skipped without breaking the server (docs/EXTENDING.md).
        ExtensionLoader::createDefault()->loadTools($registry);

        return $registry;
    }
}
