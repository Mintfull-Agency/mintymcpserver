<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Security\AuthContext;

/**
 * Confirmation tokens of the risky writes: a dry run issues one, the write with dry_run=false must
 * bring it back.
 *
 * A token confirms one scope (the name of the tool) with one set of arguments (canonical JSON,
 * without dry_run and confirmation_token), for one shop, one connection (manual key or OAuth grant)
 * and one employee. It is valid TTL_SECONDS and for a single write. Only its SHA-256 hash is stored.
 *
 * McpServer uses it for every tool that declares dry_run. The scope is a free string so that a
 * caller writing several things at once (a batch) can issue one token for the whole of it:
 * issue() on its dry run, redeem() before it writes.
 *
 * @api issue(), verify(), consume() and redeem()
 */
class WriteConfirmation
{
    public const TTL_SECONDS = 600;

    /** The argument added to every tool that declares dry_run (see DryRunContract). */
    public const ARGUMENT = 'confirmation_token';

    /** Key of a dry run answer, true when the same call would be refused with dry_run=false. */
    public const WOULD_BE_REFUSED = 'would_be_refused';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly WriteConfirmationRepository $repository,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * Issues a token for a dry run that just succeeded. Expired tokens are purged first.
     *
     * @param array<mixed> $arguments the arguments of the dry run (dry_run and confirmation_token are ignored)
     *
     * @throws \RuntimeException when the token cannot be stored
     */
    public function issue(string $scope, array $arguments, AuthContext $context): IssuedConfirmation
    {
        $now = $this->now();
        // In UTC: adding seconds to a local time would be off by an hour across a change of daylight saving time.
        $expiresAt = $now->modify('+' . self::TTL_SECONDS . ' seconds');
        $token = bin2hex(random_bytes(16));

        $this->repository->purgeExpired($now);
        if (!$this->repository->add(
            self::hashToken($token),
            $scope,
            self::argumentsHash($scope, $arguments),
            $context->idShop,
            (int) $context->employee->id,
            $context->token->id,
            $now,
            $expiresAt
        )) {
            throw new \RuntimeException('The confirmation token could not be stored.');
        }

        return new IssuedConfirmation($token, $expiresAt);
    }

    /**
     * Whether a dry run that went through says that the same write would be refused (over a price limit,
     * overlapping dates...): a token for it could only be lost, so none is issued.
     *
     * @param array<mixed> $data the structured answer of the dry run
     */
    public static function wouldBeRefused(array $data): bool
    {
        return true === ($data[self::WOULD_BE_REFUSED] ?? null);
    }

    /**
     * Whether the token confirms this write, without consuming it.
     *
     * @param array<mixed> $arguments the arguments of the write
     *
     * @return ConfirmationRefusal|null null when the token is valid
     */
    public function verify(string $scope, array $arguments, ?string $token, AuthContext $context): ?ConfirmationRefusal
    {
        $token = null === $token ? '' : trim($token);
        if ('' === $token) {
            return ConfirmationRefusal::MISSING;
        }
        $row = $this->repository->find(self::hashToken($token));
        if (null === $row) {
            return ConfirmationRefusal::UNKNOWN;
        }
        // Checked first: a token of another connection says nothing else about itself.
        if ($row['id_shop'] !== $context->idShop
            || $row['id_employee'] !== (int) $context->employee->id
            || $row['id_token'] !== $context->token->id
        ) {
            return ConfirmationRefusal::OTHER_CONNECTION;
        }
        if ($row['used']) {
            return ConfirmationRefusal::USED;
        }
        if ($row['expires_at'] <= $this->now()) {
            return ConfirmationRefusal::EXPIRED;
        }
        if ($row['tool'] !== $scope) {
            return ConfirmationRefusal::OTHER_TOOL;
        }
        if (!hash_equals($row['arguments_hash'], self::argumentsHash($scope, $arguments))) {
            return ConfirmationRefusal::OTHER_ARGUMENTS;
        }

        return null;
    }

    /**
     * Consumes a token atomically: of two parallel calls, only one gets it.
     *
     * @return ConfirmationRefusal|null null when this call consumed the token
     *
     * @throws \RuntimeException when the token is valid but could not be marked used (database error)
     */
    public function consume(string $token, AuthContext $context): ?ConfirmationRefusal
    {
        $now = $this->now();
        if ($this->repository->markUsed(self::hashToken(trim($token)), $now)) {
            return null;
        }
        // Lost the race, or expired between the check and now.
        $row = $this->repository->find(self::hashToken(trim($token)));
        if (null !== $row && !$row['used']) {
            if ($row['expires_at'] <= $now) {
                return ConfirmationRefusal::EXPIRED;
            }
            // Still unused and valid: the UPDATE itself failed (lock wait timeout, lost connection).
            throw new \RuntimeException('The confirmation token could not be consumed.');
        }

        return ConfirmationRefusal::USED;
    }

    /**
     * verify() then consume(): what a write calls right before it changes anything.
     *
     * @param array<mixed> $arguments
     *
     * @return ConfirmationRefusal|null null when the write may go on
     *
     * @throws \RuntimeException when the token is valid but could not be marked used (database error)
     */
    public function redeem(string $scope, array $arguments, ?string $token, AuthContext $context): ?ConfirmationRefusal
    {
        return $this->verify($scope, $arguments, $token, $context) ?? $this->consume((string) $token, $context);
    }

    /**
     * The canonical JSON of the arguments a token confirms: object keys sorted at every level (lists
     * keep their order), dry_run and confirmation_token left out, and top-level nulls dropped (a tool
     * reads a null argument as a missing one).
     *
     * @param array<mixed> $arguments
     */
    public static function canonicalArguments(array $arguments): string
    {
        unset($arguments[DryRunContract::ARGUMENT], $arguments[self::ARGUMENT]);
        $arguments = array_filter($arguments, static fn (mixed $value): bool => null !== $value);

        return json_encode(
            self::sortKeys($arguments),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        );
    }

    /**
     * @param array<mixed> $arguments
     */
    public static function argumentsHash(string $scope, array $arguments): string
    {
        return hash('sha256', $scope . "\n" . self::canonicalArguments($arguments));
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map([self::class, 'sortKeys'], $value);
        if (array_is_list($value)) {
            return $value;
        }
        ksort($value, SORT_STRING);

        // A JSON object, even when its sorted keys are 0, 1...: {"1": A, "0": B} must never read as [B, A].
        return (object) $value;
    }
}
