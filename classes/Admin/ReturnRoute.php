<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

/**
 * Where a settings action sends the employee back: a fixed list of module pages, never an URL
 * taken from the request (no open redirect).
 */
final class ReturnRoute
{
    public const SETTINGS = 'mintymcpserver_settings';

    /** Value of the "return_to" field => route name */
    private const ALLOWED = [
        'settings' => self::SETTINGS,
        'tokens' => 'mintymcpserver_tokens',
    ];

    public static function resolve(mixed $returnTo): string
    {
        return is_string($returnTo) && isset(self::ALLOWED[$returnTo]) ? self::ALLOWED[$returnTo] : self::SETTINGS;
    }
}
