<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

/**
 * The tables of the messages to customers could not be read or written (missing after an
 * incomplete upgrade, database error). The daily cap, the delay per customer and the
 * unsubscriptions depend on them, so nothing is sent.
 */
final class CustomerMessageStoreException extends \RuntimeException
{
}
