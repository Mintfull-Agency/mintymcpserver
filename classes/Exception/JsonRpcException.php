<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * Protocol level error, returned as a JSON-RPC error object.
 */
class JsonRpcException extends \RuntimeException
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;
}
