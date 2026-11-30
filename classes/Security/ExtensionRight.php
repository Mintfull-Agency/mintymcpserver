<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * A right declared by another module, on its own back-office tab or on a built-in one.
 *
 * Its identifier starts with the technical name of the module ("mymodule.reports.read"):
 * it is the OAuth scope stored on tokens, so it must never change once published.
 * Extension rights are disabled until a super administrator ticks them in the module settings,
 * and the employee still needs the matching permission in their PrestaShop profile.
 *
 * @api
 */
final class ExtensionRight implements RightInterface
{
    public const PERMISSIONS = ['read', 'create', 'update', 'delete'];
    public const MAX_ID_LENGTH = 100;
    public const MAX_LABEL_LENGTH = 128;

    /** Same as RightInterface::id(), so code written for Capability::$value keeps working. */
    public readonly string $value;

    private readonly string $module;

    /**
     * @param string $id "<module>.<name>", lower case: letters, digits and "_" (the module part may also hold "-")
     * @param string $tabClassName back-office tab whose permission the employee must hold (your own AdminMyModuleReports, or AdminOrders...)
     * @param string $permission read, create, update or delete
     * @param string $label shown on the settings, token and consent pages and in permission errors
     * @param string|null $group heading of your module's rights on those pages (defaults to the module name)
     * @param bool $sensitive flags a read right that reveals personal data (write rights always are)
     *
     * @throws \InvalidArgumentException when a value is malformed
     */
    public function __construct(
        string $id,
        private readonly string $tabClassName,
        private readonly string $permission,
        private readonly string $label,
        private readonly ?string $group = null,
        private readonly bool $sensitive = false,
    ) {
        if (strlen($id) > self::MAX_ID_LENGTH || 1 !== preg_match('/^([a-z0-9][a-z0-9_-]*)(\.[a-z0-9][a-z0-9_]*)+\z/', $id, $matches)) {
            throw new \InvalidArgumentException(sprintf('Invalid right identifier "%s": expected "<module>.<name>" in lower case, %d characters at most.', $id, self::MAX_ID_LENGTH));
        }
        if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}\z/', $tabClassName)) {
            throw new \InvalidArgumentException(sprintf('Invalid back-office tab "%s" for the right "%s".', $tabClassName, $id));
        }
        if (!in_array($permission, self::PERMISSIONS, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid permission "%s" for the right "%s": use read, create, update or delete.', $permission, $id));
        }
        if (!self::isValidText($label)) {
            throw new \InvalidArgumentException(sprintf('The right "%s" needs a plain-text label of %d characters at most.', $id, self::MAX_LABEL_LENGTH));
        }
        if (null !== $group && !self::isValidText($group)) {
            throw new \InvalidArgumentException(sprintf('The group of the right "%s" must be plain text of %d characters at most.', $id, self::MAX_LABEL_LENGTH));
        }

        $this->value = $id;
        $this->module = $matches[1];
    }

    public function id(): string
    {
        return $this->value;
    }

    public function tabClassName(): string
    {
        return $this->tabClassName;
    }

    /**
     * @return 'read'|'create'|'update'|'delete'
     */
    public function permission(): string
    {
        /** @var 'read'|'create'|'update'|'delete' $permission validated in the constructor */
        $permission = $this->permission;

        return $permission;
    }

    public function psRole(): string
    {
        return sprintf('ROLE_MOD_TAB_%s_%s', strtoupper($this->tabClassName), strtoupper($this->permission));
    }

    public function isWrite(): bool
    {
        return 'read' !== $this->permission;
    }

    public function isSensitive(): bool
    {
        return $this->sensitive || $this->isWrite();
    }

    /**
     * One group per module, whatever the heading: "module:<name>".
     */
    public function group(): string
    {
        return self::groupKey($this->module);
    }

    public function groupLabel(): string
    {
        return $this->group ?? $this->module;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function module(): string
    {
        return $this->module;
    }

    public static function groupKey(string $module): string
    {
        return 'module:' . $module;
    }

    private static function isValidText(string $text): bool
    {
        return '' !== trim($text)
            && mb_strlen($text) <= self::MAX_LABEL_LENGTH
            && 0 === preg_match('/[<>\x00-\x1F\x7F]/u', $text);
    }
}
