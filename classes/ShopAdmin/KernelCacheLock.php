<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

/**
 * The lock PrestaShop 8 takes while it clears its Symfony cache (AppKernel::locksCacheClear()): the
 * back-office requests that start meanwhile wait for its release before they load their container.
 *
 * PrestaShop 9 replaced it with CacheClearLocker, one lock per application; PrestaShop 1.7 has none.
 * The kernel is only instantiated, never booted: it gives the path of the lock file, nothing more.
 */
class KernelCacheLock
{
    private ?\AppKernel $kernel = null;

    public function isSupported(): bool
    {
        return class_exists(\AppKernel::class) && method_exists(\AppKernel::class, 'locksCacheClear');
    }

    /**
     * False when another process holds the lock, or when its file cannot be written.
     */
    public function lock(): bool
    {
        // As the back office builds it (admin-dev/index.php): the lock file is named after both values.
        $kernel = new \AppKernel(_PS_ENV_, _PS_MODE_DEV_);
        if (!$kernel->locksCacheClear()) {
            return false;
        }
        $this->kernel = $kernel;

        return true;
    }

    public function unlock(): void
    {
        if (null !== $this->kernel) {
            $this->kernel->unlocksCacheClear();
            $this->kernel = null;
        }
    }
}
