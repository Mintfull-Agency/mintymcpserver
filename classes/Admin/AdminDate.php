<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

/**
 * Dates of the back-office pages, in the day/month/year order the shop owners read.
 */
final class AdminDate
{
    public const FORMAT = 'd/m/Y H:i';

    public static function format(?\DateTimeInterface $date): ?string
    {
        return $date?->format(self::FORMAT);
    }

    /**
     * A DATETIME column ("2026-11-21 14:05:09"); the raw value when it is not a date.
     */
    public static function fromDatabase(?string $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);

        return false === $date ? $value : $date->format(self::FORMAT);
    }
}
