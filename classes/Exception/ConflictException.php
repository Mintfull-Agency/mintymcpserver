<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * The request is valid but clashes with the current state of the shop (duplicate code, email
 * already used, order already in that status...).
 *
 * @api
 */
class ConflictException extends ToolException
{
    public function errorCode(): string
    {
        return 'conflict';
    }
}
