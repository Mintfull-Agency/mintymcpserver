<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * Login refused on the authorization page. The message is an English translation key shown to the
 * employee (domain Modules.Mintymcpserver.Shop).
 */
class LoginFailedException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     * @param bool $restart the login cannot go on: the employee starts again from the password
     */
    public function __construct(string $message, public readonly array $parameters = [], public readonly bool $restart = false)
    {
        parent::__construct($message);
    }
}
