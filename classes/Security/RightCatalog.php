<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Extension\ExtensionLoader;

/**
 * Every right known on this request: the built-in Capability cases, then the rights other
 * modules declared through the actionMintyMcpServerRegisterRights hook.
 *
 * Whatever iterates over "all the rights" (access resolution, settings, consent screen,
 * OAuth metadata, stored scopes) goes through the catalog, so a right declared by a module
 * behaves exactly like a built-in one. A stored value the catalog does not know (module
 * uninstalled since) is ignored: the token keeps working with its other rights.
 */
final class RightCatalog
{
    /** Rights one module may declare, so that a faulty module cannot flood the settings page. */
    public const MAX_RIGHTS_PER_MODULE = 50;

    private static ?self $shared = null;

    /** @var array<string, ExtensionRight> keyed by identifier, in registration order */
    private array $extensions = [];

    private bool $frozen = false;

    /**
     * The catalog of this request, built once: built-in rights plus the rights of the modules
     * hooked on actionMintyMcpServerRegisterRights. A call made while the hook runs gets the
     * catalog being built (no recursion).
     */
    public static function shared(): self
    {
        if (null === self::$shared) {
            self::$shared = new self();
            ExtensionLoader::createDefault()->loadRights(self::$shared);
            self::$shared->freeze();
        }

        return self::$shared;
    }

    /**
     * Replaces the request catalog (tests, CLI). null rebuilds it on next use.
     */
    public static function useShared(?self $catalog): void
    {
        self::$shared = $catalog;
    }

    /**
     * Adds a module right. Called by RightRegistrar, which knows which module is running.
     *
     * @internal modules use the RightRegistrar they receive in the hook parameters
     *
     * @throws \InvalidArgumentException when the right belongs to another module, redefines a built-in right or is declared twice
     */
    public function register(ExtensionRight $right, string $module): void
    {
        if ($this->frozen) {
            throw new \LogicException(sprintf('The right "%s" comes too late: rights are declared in the actionMintyMcpServerRegisterRights hook only.', $right->id()));
        }
        if (null !== Capability::tryFrom($right->id())) {
            throw new \InvalidArgumentException(sprintf('The right "%s" is built in: a module cannot redefine it.', $right->id()));
        }
        if ($right->module() !== strtolower($module)) {
            throw new \InvalidArgumentException(sprintf('The module "%s" cannot declare the right "%s": its identifier must start with "%s.".', $module, $right->id(), strtolower($module)));
        }
        if (isset($this->extensions[$right->id()])) {
            throw new \InvalidArgumentException(sprintf('The right "%s" is already declared.', $right->id()));
        }
        if (count($this->extensionsOf($right->module())) >= self::MAX_RIGHTS_PER_MODULE) {
            throw new \InvalidArgumentException(sprintf('The module "%s" declares more than %d rights.', $module, self::MAX_RIGHTS_PER_MODULE));
        }

        $this->extensions[$right->id()] = $right;
    }

    /**
     * No right can be added once the hook has run.
     */
    public function freeze(): void
    {
        $this->frozen = true;
    }

    /**
     * Built-in rights first, then module rights in registration order.
     *
     * @return list<RightInterface>
     */
    public function all(): array
    {
        return array_merge(Capability::cases(), array_values($this->extensions));
    }

    /**
     * @return list<ExtensionRight>
     */
    public function extensions(): array
    {
        return array_values($this->extensions);
    }

    /**
     * @return list<ExtensionRight>
     */
    public function extensionsOf(string $module): array
    {
        return array_values(array_filter(
            $this->extensions,
            static fn (ExtensionRight $right): bool => $right->module() === $module
        ));
    }

    public function get(string $id): ?RightInterface
    {
        return Capability::tryFrom($id) ?? $this->extensions[$id] ?? null;
    }

    public function has(RightInterface $right): bool
    {
        return null !== $this->get($right->id());
    }

    /**
     * Heading of a group of module rights ("module:<name>"), null for a built-in group.
     */
    public function groupLabel(string $group): ?string
    {
        foreach ($this->extensions as $right) {
            if ($right->group() === $group) {
                return $right->groupLabel();
            }
        }

        return null;
    }

    /**
     * Builds a de-duplicated list from raw values (stored scopes, form fields, OAuth scope),
     * silently ignoring unknown ones.
     *
     * @param iterable<mixed> $values
     *
     * @return list<RightInterface>
     */
    public function fromValues(iterable $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                continue;
            }
            $right = $this->get($value);
            if (null !== $right) {
                $result[$right->id()] = $right;
            }
        }

        return array_values($result);
    }

    /**
     * Ready-made sets: "read" and "catalog" hold built-in rights only, "full" holds every right.
     *
     * @return array<string, list<RightInterface>>
     */
    public function presets(): array
    {
        $presets = Capability::presets();
        $presets['full'] = $this->all();

        return $presets;
    }

    /**
     * Shortcut for RightCatalog::shared()->fromValues().
     *
     * @param iterable<mixed> $values
     *
     * @return list<RightInterface>
     */
    public static function resolve(iterable $values): array
    {
        return self::shared()->fromValues($values);
    }

    /**
     * @param array<RightInterface> $rights
     *
     * @return list<string>
     */
    public static function ids(array $rights): array
    {
        return array_values(array_map(static fn (RightInterface $right): string => $right->id(), $rights));
    }

    /**
     * Rights of $left also present in $right, compared by identifier.
     *
     * @param array<RightInterface> $left
     * @param array<RightInterface> $right
     *
     * @return list<RightInterface>
     */
    public static function intersect(array $left, array $right): array
    {
        $rightIds = self::ids($right);

        return array_values(array_filter(
            $left,
            static fn (RightInterface $item): bool => in_array($item->id(), $rightIds, true)
        ));
    }

    /**
     * @param array<RightInterface> $rights
     */
    public static function contains(array $rights, RightInterface $right): bool
    {
        return in_array($right->id(), self::ids($rights), true);
    }

    /**
     * @param array<RightInterface> $rights
     *
     * @return list<RightInterface>
     */
    public static function onlyBuiltIn(array $rights): array
    {
        return array_values(array_filter($rights, static fn (RightInterface $right): bool => $right instanceof Capability));
    }

    /**
     * @param array<RightInterface> $rights
     *
     * @return list<ExtensionRight>
     */
    public static function onlyExtensions(array $rights): array
    {
        return array_values(array_filter($rights, static fn (RightInterface $right): bool => $right instanceof ExtensionRight));
    }
}
