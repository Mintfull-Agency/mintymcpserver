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
 * Symfony caches are removed as the core SymfonyCacheClearer does: the core lock is taken first
 * (the requests that start meanwhile wait until it is done), then, once this answer is built, the
 * kernel folders and the legacy files that depend on the enabled modules are removed. PrestaShop 9
 * has one lock per application (CacheClearLocker), PrestaShop 8 one for its only kernel (KernelCacheLock).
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
    /**
     * Doctrine proxies of the PrestaShop 8 kernel: outside debug mode the front container loads them from
     * there and cannot write them, only the back-office kernel does, each time it compiles its container.
     */
    private const KERNEL_PROXIES = 'doctrine';
    /** End of the name of the lock file of AppKernel (PrestaShop 8), inside the folder that is cleared. */
    private const KERNEL_LOCK_SUFFIX = '.cache_clear.lock';
    private const UNDER_LOCK = 'Symfony caches removed under the core lock right after this answer';

    /** What the removal already planned for the end of this request does; static: each tool has its own clearer. */
    private static ?string $planned = null;

    private readonly KernelCacheLock $kernelLock;

    /** @var \Closure(\Closure(): void): void */
    private readonly \Closure $defer;

    /**
     * @param (\Closure(\Closure(): void): void)|null $defer runs a task at the end of the request
     * @param string|null $kernelCacheDir cache folder of the PrestaShop 8 kernel (null: _PS_CACHE_DIR_)
     */
    public function __construct(
        private readonly ModuleLogger $logger,
        ?KernelCacheLock $kernelLock = null,
        ?\Closure $defer = null,
        private readonly ?string $kernelCacheDir = null,
    ) {
        $this->kernelLock = $kernelLock ?? new KernelCacheLock();
        $this->defer = $defer ?? static function (\Closure $task): void {
            register_shutdown_function($task);
        };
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

        $symfony = $this->scheduleSymfonyRemoval();

        return [
            'steps' => $symfony['scheduled'] ? array_merge(['symfony'], $steps) : $steps,
            'through' => 'legacy calls (' . $symfony['how'] . ')',
        ];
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
            $this->removeEntry($fs, $cacheRoot . '/' . $environment . '/' . $application);
            $environments[$environment] = true;
        }
        foreach (array_keys($environments) as $environment) {
            $dir = $cacheRoot . '/' . $environment;
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
                if (in_array($entry, ['.', '..'], true) || in_array($entry, self::APPLICATIONS, true) || in_array($entry, self::KEPT, true)) {
                    continue;
                }
                $this->removeEntry($fs, $dir . '/' . $entry);
            }
        }
    }

    /**
     * PrestaShop 8 and older: one kernel, whose cache is the whole folder of the environment, legacy
     * entries included. Everything goes except the kept entries, the Doctrine proxies and the lock file the
     * waiting requests watch.
     *
     * The services of the compiled container (Container<hash>/) are read one by one by the requests that
     * are still running: as cache:clear does, the folder stays with a ".legacy" marker next to it, and
     * goes when Symfony compiles another container or on the next clearing. No new request uses it: the
     * file that leads to it is removed.
     */
    public function removeKernelCache(string $cacheDir): void
    {
        $fs = new Filesystem();
        $cacheDir = rtrim($cacheDir, '/') . '/';
        $entries = is_dir($cacheDir) ? array_diff(scandir($cacheDir) ?: [], ['.', '..', self::KERNEL_PROXIES], self::KEPT) : [];
        foreach ($entries as $entry) {
            if (str_ends_with($entry, self::KERNEL_LOCK_SUFFIX)) {
                continue;
            }
            if (1 === preg_match('/^Container\w{7}$/', $entry) && !in_array($entry . '.legacy', $entries, true)) {
                $fs->touch($cacheDir . $entry . '.legacy');
                continue;
            }
            $this->removeEntry($fs, $cacheDir . $entry);
        }
    }

    /**
     * An entry that cannot be deleted (written by root from a console...) must not keep the next ones.
     */
    private function removeEntry(Filesystem $fs, string $path): void
    {
        try {
            $fs->remove($path);
        } catch (\Throwable $e) {
            $this->logger->error('Symfony cache entry not removed: ' . $e->getMessage(), ['entry' => basename($path)]);
        }
    }

    /**
     * Takes the locks of the core right away and removes the Symfony caches at the end of the request.
     * PrestaShop 9 has one cache folder and one lock per application and environment.
     *
     * @return array{scheduled: bool, how: string} how: what happens to the Symfony caches, or why they stay
     */
    private function scheduleSymfonyRemoval(): array
    {
        if (null !== self::$planned) {
            // Cleared twice in one request (JSON-RPC batch): the lock is ours, and the removal is still to come.
            return ['scheduled' => true, 'how' => self::$planned];
        }
        if (!class_exists(CacheClearLocker::class)) {
            return $this->scheduleKernelRemoval();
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
            return $this->notLocked();
        }

        return $this->removeAtTheEnd(
            self::UNDER_LOCK,
            fn () => $this->removeSymfonyCaches(_PS_ROOT_DIR_ . '/var/cache', $locked),
            static function () use ($locked): void {
                foreach ($locked as [$environment, $application]) {
                    CacheClearLocker::unlock($environment, $application);
                }
            }
        );
    }

    /**
     * PrestaShop 8 and older, without CacheClearLocker: the cache of the current environment, as its back office does.
     *
     * @return array{scheduled: bool, how: string}
     */
    private function scheduleKernelRemoval(): array
    {
        $supported = $this->kernelLock->isSupported();
        if ($supported && !$this->kernelLock->lock()) {
            return $this->notLocked();
        }

        return $this->removeAtTheEnd(
            $supported ? self::UNDER_LOCK : 'Symfony caches removed right after this answer, without a lock: this PrestaShop version has none',
            fn () => $this->removeKernelCache($this->kernelCacheDir ?? _PS_CACHE_DIR_),
            fn () => $this->kernelLock->unlock()
        );
    }

    /**
     * @return array{scheduled: bool, how: string}
     */
    private function notLocked(): array
    {
        $how = 'Symfony caches left as they are: another process is clearing them, or their lock file in var/cache cannot be written';
        $this->logger->warning($how);

        return ['scheduled' => false, 'how' => $how];
    }

    /**
     * @param \Closure(): void $remove
     * @param \Closure(): void $unlock
     *
     * @return array{scheduled: bool, how: string}
     */
    private function removeAtTheEnd(string $how, \Closure $remove, \Closure $unlock): array
    {
        self::$planned = $how;
        ($this->defer)(function () use ($remove, $unlock): void {
            try {
                $remove();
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
                self::$planned = null;
                $unlock();
            }
        });

        return ['scheduled' => true, 'how' => $how];
    }
}
