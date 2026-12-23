<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Export\ExportDownload;
use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\Http\OutputGuard;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\TokenAuthenticator;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Download of an archive made by orders_export_documents:
 * index.php?fc=module&module=mintymcpserver&controller=export&id=<32 hex>.
 *
 * The link is the only key (like a pre-signed URL): it lasts one hour and dies with the
 * connection that asked for it, or with the access of its owner (rights on orders and personal data included).
 * As for the MCP endpoint, the storefront initialisation is skipped.
 */
class MintyMcpServerExportModuleFrontController extends ModuleFrontController
{
    /** @var MintyMcpServer */
    public $module;

    public function __construct()
    {
        parent::__construct();
        $this->ajax = true;
        $this->content_only = true;
        $this->display_header = false;
        $this->display_footer = false;
    }

    public function init(): void
    {
        OutputGuard::start();
        Controller::init();
        $this->context->cookie->disallowWriting();
    }

    public function initContent(): void
    {
    }

    public function displayAjax(): void
    {
        $found = null;
        try {
            $db = Db::getInstance();
            $logger = new ModuleLogger();
            $tokens = new TokenRepository($db);
            $settings = new ModuleSettings();
            $permissionChecker = new EmployeePermissionChecker();
            $download = new ExportDownload(
                ExportStore::createDefault(),
                $tokens,
                new AuditLogRepository($db, $logger),
                new TokenAuthenticator($tokens, new AccessResolver($settings, $permissionChecker), $permissionChecker, $settings),
                $logger
            );
            $found = $download->resolve((string) Tools::getValue('id'), (int) $this->context->shop->id, McpServerFactory::clientIp());
        } catch (Throwable $e) {
            (new ModuleLogger())->error('Export download failure: ' . $e->getMessage(), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }

        OutputGuard::discard();
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex');

        if (null === $found || !is_file($found['path'])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'This download link does not exist or has expired. Ask the AI assistant for a new export.';

            return;
        }

        $export = $found['export'];
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $export->fileName . '"');
        header('Content-Length: ' . (string) filesize($found['path']));
        readfile($found['path']);
    }
}
