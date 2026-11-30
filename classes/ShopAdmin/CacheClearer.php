<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PrestaShop\Autoload\PrestashopAutoload;
use PrestaShop\PrestaShop\Adapter\SymfonyContainer;
use PrestaShop\PrestaShop\Core\Cache\Clearer\CacheClearerInterface;
use PrestaShop\PrestaShop\Core\Util\CacheClearLocker;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Clears the caches the way the "Clear cache" button of Advanced Parameters > Performance does
 * (the core service prestashop.core.cache.clearer.cache_clearer_chain).
 *
 * The MCP endpoint is a front controller without the back-office Symfony kernel, so the chain is
 * used only when a container offers it. Otherwise its steps run through their legacy calls, except
 * the Symfony one: Tools::clearSf2Cache() would remove the whole var/cache/<env> folder with no
 * lock, while back-office and API requests may be loading their container from it. Instead the
 * Symfony caches are removed as the core SymfonyCacheClearer does: every application is locked
 * with CacheClearLocker first (their requests wait until it is done), then, once this answer is
 * built, their kernel folders and the legacy files that depend on the enabled modules are removed.
 * The Smarty folder and the class index, cleared and rebuilt just before, are kept so that the
 * storefront requests running meanwhile do not lose them.
 */
class CacheClearer
{
    public const CHAIN = 'prestashop.core.cache.clearer.cache_clearer_chain';
    public const STEPS = ['symfony', 'smarty', 'xml', 'media', 'class_index'];

    private const ENVIRONMENTS = ['prod', 'dev'];
    private const APPLICATIONS = ['admin', 'admin-api', 'front'];
    /** Entries of var/cache/<env> rebuilt here before the Symfony step: removing them would race with running pages. */
    private const KEPT = ['smarty', 'class_index.php'];

    public function __construct(private readonly ModuleLogger $logger)
    {
    }

    /**
     * @return array{steps: list<string>, through: string}
     */
    public function clearAll(): array
    {
        $container = SymfonyContainer::getInstance();
        if (null !== $container && $container->has(self::CHAIN)) {
            $chain = $container->get(self::CHAIN);
            if ($chain instanceof CacheClearerInterface) {
                $chain->clear();

                return ['steps' => array_merge(self::STEPS, ['doctrine']), 'through' => 'core cache clearer chain'];
            }
        }

        \Tools::clearSmartyCache();
        \Tools::clearXMLCache();
        \Media::clearCache();
        PrestashopAutoload::getInstance()->generateIndex();
        $steps = ['smarty', 'xml', 'media', 'class_index'];

        if ($this->scheduleSymfonyRemoval()) {
            return ['steps' => array_merge(['symfony'], $steps), 'through' => 'legacy calls (Symfony caches removed under the core lock right after this answer)'];
        }

        return ['steps' => $steps, 'through' => 'legacy calls (Symfony caches left as they are: another process is clearing them)'];
    }

    /**
     * Smarty cache and compiled templates only, as a page layout change does.
     */
    public function clearSmarty(): void
    {
        \Tools::clearSmartyCache();
    }

    /**
     * Removes the kernel folders of the locked applications, then the legacy entries of their
     * environments (legacy front container, module list cache...), except the kept ones.
     *
     * @param list<array{0: string, 1: string}> $locked environment and application pairs
     */
    public function removeSymfonyCaches(string $cacheRoot, array $locked): void
    {
        $fs = new Filesystem();
        $environments = [];
        foreach ($locked as [$environment, $application]) {
            $fs->remove($cacheRoot . '/' . $environment . '/' . $application);
            $environments[$environment] = true;
        }
        foreach (array_keys($environments) as $environment) {
            $dir = $cacheRoot . '/' . $environment;
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
                if (in_array($entry, ['.', '..'], true) || in_array($entry, self::APPLICATIONS, true) || in_array($entry, self::KEPT, true)) {
                    continue;
                }
                $fs->remove($dir . '/' . $entry);
            }
        }
    }

    /**
     * Locks every application and environment right away, as the core does, and removes their
     * caches at the end of the request; false when another process already clears them all.
     */
    private function scheduleSymfonyRemoval(): bool
    {
        // Present in every PrestaShop 9 release; kept guarded so a missing class never breaks the call.
        if (!class_exists(CacheClearLocker::class)) {
            $this->logger->warning('Symfony cache not cleared: CacheClearLocker is missing from this PrestaShop version.');

            return false;
        }
        $locked = [];
        foreach (self::ENVIRONMENTS as $environment) {
            foreach (self::APPLICATIONS as $application) {
                // A failed lock means another process is clearing this application: it is left to it.
                if (CacheClearLocker::lock($environment, $application)) {
                    $locked[] = [$environment, $application];
                }
            }
        }
        if ([] === $locked) {
            return false;
        }

        register_shutdown_function(function () use ($locked): void {
            try {
                $this->removeSymfonyCaches(_PS_ROOT_DIR_ . '/var/cache', $locked);
            } catch (\Throwable $e) {
                $this->logger->error('Symfony cache not fully cleared: ' . $e->getMessage(), ['file' => $e->getFile() . ':' . $e->getLine()]);
            } finally {
                // The JSON answer is already in the output buffer: whatever a module prints here must not reach it.
                ob_start();
                try {
                    \Hook::exec('actionClearSf2Cache');
                } catch (\Throwable $e) {
                    $this->logger->error('actionClearSf2Cache failed: ' . $e->getMessage(), ['file' => $e->getFile() . ':' . $e->getLine()]);
                } finally {
                    ob_end_clean();
                }
                foreach ($locked as [$environment, $application]) {
                    CacheClearLocker::unlock($environment, $application);
                }
            }
        });

        return true;
    }
}
