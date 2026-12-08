<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

/**
 * A file cannot join an export: too heavy, or the archive is full.
 *
 * @api
 */
final class ExportLimitReached extends \RuntimeException
{
}
