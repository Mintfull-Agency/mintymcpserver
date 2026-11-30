<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * @api
 */
class NotFoundException extends ToolException
{
    public function errorCode(): string
    {
        return 'not_found';
    }

    public function auditStatus(): string
    {
        return 'invalid';
    }
}
