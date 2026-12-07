<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * Whether the OAuth login page of a shop answers at all.
 *
 * The page is only needed for the few minutes an employee spends connecting an MCP client: closed, it
 * answers like any unknown address of the shop (its "page not found"), so a link sent by someone
 * else leads nowhere. Connections already made (access and refresh tokens) do not need the page.
 *
 * Stored as "always" or as the Unix time the page closes at ("0": closed). Shops installed before
 * the setting existed have no value at all: they stay always open, as they were.
 */
final class LoginPageState
{
    public const ALWAYS = 'always';
    /** Durations offered in the settings, in minutes. */
    public const DURATIONS = [15, 60, 1440];
    public const DEFAULT_DURATION = 15;

    private function __construct(
        public readonly bool $alwaysOpen,
        public readonly int $openUntil,
    ) {
    }

    public static function fromStored(mixed $value): self
    {
        if (false === $value || null === $value || self::ALWAYS === $value) {
            return self::alwaysOpen();
        }

        return is_numeric($value) && (int) $value > 0 ? new self(false, (int) $value) : self::closed();
    }

    public static function closed(): self
    {
        return new self(false, 0);
    }

    public static function alwaysOpen(): self
    {
        return new self(true, 0);
    }

    /**
     * @throws \InvalidArgumentException when the duration is not one of DURATIONS
     */
    public static function openFor(int $minutes, int $now): self
    {
        if (!in_array($minutes, self::DURATIONS, true)) {
            throw new \InvalidArgumentException(sprintf('The login page opens for %s minutes only.', implode(', ', self::DURATIONS)));
        }

        return new self(false, $now + $minutes * 60);
    }

    public function isOpen(int $now): bool
    {
        return $this->alwaysOpen || $this->openUntil > $now;
    }

    /**
     * Seconds before the page closes by itself: null when it is always open, 0 when it is closed.
     */
    public function remainingSeconds(int $now): ?int
    {
        return $this->alwaysOpen ? null : max(0, $this->openUntil - $now);
    }

    public function toStored(): string
    {
        return $this->alwaysOpen ? self::ALWAYS : (string) $this->openUntil;
    }
}
