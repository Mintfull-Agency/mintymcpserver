<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * A token could not be issued because the request is invalid (shown to the employee).
 * The message is a translation key of the Modules.Mintymcpserver.Admin domain.
 */
class TokenIssueException extends \DomainException
{
    /**
     * @param array<string, string|int> $parameters translation placeholders
     */
    public function __construct(string $message, public readonly array $parameters = [])
    {
        parent::__construct($message);
    }
}
