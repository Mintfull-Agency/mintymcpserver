<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Sales;

/**
 * The optional native modules that record visitor behaviour: without them the data does not exist,
 * and an empty list would wrongly read as "nobody searched" or "nobody looked".
 */
class StatsModules
{
    public const SEARCH = 'statssearch';
    public const DATA = 'statsdata';

    public function isInstalled(string $module): bool
    {
        return (bool) \Module::isInstalled($module);
    }

    public function isActive(string $module): bool
    {
        return $this->isInstalled($module) && (bool) \Module::isEnabled($module);
    }

    /**
     * statsdata's "Save global page views" setting, off on a fresh install.
     */
    public function pageViewsSaved(): bool
    {
        return (bool) \Configuration::get('PS_STATSDATA_PAGESVIEWS');
    }

    /**
     * Shop Parameters > Search > Minimum word length: shorter terms are not real searches.
     */
    public function minWordLength(): int
    {
        return max(1, (int) \Configuration::get('PS_SEARCH_MINWORDLEN'));
    }
}
