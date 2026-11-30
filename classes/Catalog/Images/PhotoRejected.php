<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

/**
 * Why a dropped photo is refused. The message is English for the agent; the back office
 * translates the key, with its parameters, for the person who dropped it.
 */
final class PhotoRejected extends \InvalidArgumentException
{
    /**
     * @param array<string, string|int> $parameters "%name%" => value
     */
    public function __construct(
        public readonly string $key,
        public readonly array $parameters = [],
    ) {
        parent::__construct(strtr($key, array_map('strval', $parameters)));
    }
}
