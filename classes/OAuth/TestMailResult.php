<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * Outcome of the test e-mail sent from the settings page.
 */
enum TestMailResult: string
{
    case SENT = 'sent';
    case FAILED = 'failed';
    case MAILS_DISABLED = 'mails_disabled';
    case NO_ADDRESS = 'no_address';
    case TOO_SOON = 'too_soon';

    public function isSent(): bool
    {
        return self::SENT === $this;
    }
}
