<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

/**
 * Masks personal data when the token lacks the personal_data.read capability:
 * enough to tell customers apart, not enough to identify or contact them.
 */
final class PersonalDataMasker
{
    public static function email(?string $email): ?string
    {
        if (null === $email || '' === $email) {
            return $email;
        }

        $at = strrpos($email, '@');
        if (false === $at) {
            return '***';
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $dot = strrpos($domain, '.');
        $tld = false === $dot ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1) . '***@' . mb_substr($domain, 0, 1) . '***' . $tld;
    }

    public static function lastName(?string $lastName): ?string
    {
        if (null === $lastName || '' === $lastName) {
            return $lastName;
        }

        return mb_strtoupper(mb_substr($lastName, 0, 1)) . '.';
    }

    public static function fullName(?string $firstName, ?string $lastName, bool $reveal): string
    {
        return trim(sprintf('%s %s', (string) $firstName, $reveal ? (string) $lastName : (string) self::lastName($lastName)));
    }
}
