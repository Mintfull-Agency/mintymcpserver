<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * @api
 */
class ForbiddenException extends ToolException
{
    public function errorCode(): string
    {
        return 'permission_denied';
    }

    public function auditStatus(): string
    {
        return 'denied';
    }
}
