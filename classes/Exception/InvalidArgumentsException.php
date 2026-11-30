<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * @api
 */
class InvalidArgumentsException extends ToolException
{
    public function errorCode(): string
    {
        return 'invalid_argument';
    }

    public function auditStatus(): string
    {
        return 'invalid';
    }
}
