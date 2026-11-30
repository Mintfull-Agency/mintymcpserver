<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * A robots.txt file, read as search engines read it (RFC 9309): groups of user agents and
 * their rules, the longest matching rule decides, Allow wins a tie.
 */
final class RobotsTxt
{
    /**
     * @param list<array{user_agents: list<string>, rules: list<array{type: string, path: string}>}> $groups
     * @param list<string> $sitemaps
     */
    private function __construct(
        public readonly array $groups,
        public readonly array $sitemaps,
    ) {
    }

    public static function parse(string $content): self
    {
        $groups = [];
        $sitemaps = [];
        $current = null;
        $lastWasAgent = false;
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));
            if ('' === $line || !str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ('sitemap' === $field) {
                if ('' !== $value) {
                    $sitemaps[] = $value;
                }
                continue;
            }
            if ('user-agent' === $field) {
                if (!$lastWasAgent || null === $current) {
                    if (null !== $current) {
                        $groups[] = $current;
                    }
                    $current = ['user_agents' => [], 'rules' => []];
                }
                $current['user_agents'][] = $value;
                $lastWasAgent = true;
                continue;
            }
            $lastWasAgent = false;
            if (null !== $current && in_array($field, ['allow', 'disallow'], true)) {
                $current['rules'][] = ['type' => $field, 'path' => $value];
            }
        }
        if (null !== $current) {
            $groups[] = $current;
        }

        return new self($groups, $sitemaps);
    }

    /**
     * The groups that apply to a crawler: those naming its token, else those of "*".
     *
     * @return list<array{user_agents: list<string>, rules: list<array{type: string, path: string}>}>
     */
    public function groupsFor(string $token): array
    {
        $named = array_values(array_filter($this->groups, static fn (array $group): bool => in_array(
            strtolower($token),
            array_map('strtolower', $group['user_agents']),
            true
        )));
        if ([] !== $named) {
            return $named;
        }

        return array_values(array_filter($this->groups, static fn (array $group): bool => in_array('*', $group['user_agents'], true)));
    }

    /**
     * Whether a crawler may fetch a path (with its query string), and the rule that decides.
     *
     * @return array{allowed: bool, rule: ?string, group: ?list<string>}
     */
    public function decide(string $token, string $path): array
    {
        $groups = $this->groupsFor($token);
        if ([] === $groups) {
            return ['allowed' => true, 'rule' => null, 'group' => null];
        }
        $best = null;
        $bestLength = -1;
        foreach ($groups as $group) {
            foreach ($group['rules'] as $rule) {
                // An empty Disallow blocks nothing.
                if ('' === $rule['path'] || !self::matches($rule['path'], $path)) {
                    continue;
                }
                $length = strlen($rule['path']);
                if ($length > $bestLength || ($length === $bestLength && 'allow' === $rule['type'])) {
                    $best = $rule;
                    $bestLength = $length;
                }
            }
        }

        return [
            'allowed' => null === $best || 'allow' === $best['type'],
            'rule' => null === $best ? null : ucfirst($best['type']) . ': ' . $best['path'],
            'group' => array_values(array_unique(array_merge(...array_map(static fn (array $group): array => $group['user_agents'], $groups)))),
        ];
    }

    /**
     * Whether a group blocks the whole site.
     *
     * @param array{user_agents: list<string>, rules: list<array{type: string, path: string}>} $group
     */
    public static function blocksAll(array $group): bool
    {
        foreach ($group['rules'] as $rule) {
            if ('disallow' === $rule['type'] && in_array($rule['path'], ['/', '/*', '*'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Robots.txt pattern matching: "*" matches any sequence, a final "$" anchors the end.
     */
    public static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        if ($anchored) {
            $pattern = substr($pattern, 0, -1);
        }
        $regex = '#^' . implode('.*', array_map(static fn (string $part): string => preg_quote($part, '#'), explode('*', $pattern))) . ($anchored ? '$' : '') . '#';

        return 1 === preg_match($regex, $path);
    }
}
