<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * Finds the pages a buyer, a search engine or an answer engine looks for before trusting
 * a shop (legal notice, terms, shipping, returns, privacy) among its CMS pages, and says
 * what is missing. It reports what exists: what a policy must say is the merchant's business.
 */
final class StorePolicies
{
    public const TYPES = ['legal_notice', 'terms', 'shipping', 'returns', 'privacy'];

    /** A policy page under this number of words is hardly a policy. */
    public const MIN_WORDS = 100;

    /** Roles of ps_cms_role (set by the legal compliance modules) by policy type. */
    private const ROLES = [
        'legal_notice' => 'LEGAL_NOTICE',
        'terms' => 'LEGAL_CONDITIONS',
        'shipping' => 'LEGAL_SHIP_PAY',
        'returns' => 'LEGAL_REVOCATION',
        'privacy' => 'LEGAL_PRIVACY',
    ];

    /** Keywords (accents removed, lower case) in English, French, Spanish, German and Italian, matched at the start of a word. */
    private const KEYWORDS = [
        'legal_notice' => ['legal notice', 'mentions legales', 'notice legale', 'aviso legal', 'impressum', 'imprint', 'note legali', 'informations legales'],
        'terms' => ['terms', 'conditions generales', 'cgv', 'cgu', 'conditions de vente', 'condiciones generales', 'agb', 'geschaftsbedingungen', 'termini e condizioni', 'condizioni generali'],
        'shipping' => ['shipping', 'delivery', 'livraison', 'expedition', 'envio', 'envios', 'versand', 'lieferung', 'spedizion', 'consegna'],
        'returns' => ['return', 'refund', 'retour', 'rembourse', 'retractation', 'devolucion', 'desistimiento', 'ruckgabe', 'widerruf', 'rimbors', 'recesso'],
        'privacy' => ['privacy', 'confidentialite', 'donnees personnelles', 'vie privee', 'rgpd', 'gdpr', 'privacidad', 'datenschutz', 'protezione dei dati'],
    ];

    /**
     * @param list<array{id: int, title: string, link_rewrite: string, words: int, active: bool, indexation: bool}> $pages CMS pages of the shop
     * @param int $termsPageId PS_CONDITIONS_CMS_ID, 0 for none
     * @param array<string, int> $roles id_cms by role name
     *
     * @return array<string, array{found: bool, matched_by: ?string, page: ?array{id: int, title: string, link_rewrite: string, words: int, active: bool, indexation: bool}, candidates: list<array{id: int, title: string}>}>
     */
    public static function match(array $pages, int $termsPageId, array $roles): array
    {
        $byId = [];
        foreach ($pages as $page) {
            $byId[$page['id']] = $page;
        }
        $result = [];
        foreach (self::TYPES as $type) {
            $match = null;
            $matchedBy = null;
            if ('terms' === $type && isset($byId[$termsPageId])) {
                [$match, $matchedBy] = [$byId[$termsPageId], 'setting'];
            } elseif (isset($roles[self::ROLES[$type]], $byId[$roles[self::ROLES[$type]]])) {
                [$match, $matchedBy] = [$byId[$roles[self::ROLES[$type]]], 'role'];
            }
            $candidates = [];
            foreach (['link_rewrite' => 'url', 'title' => 'title'] as $field => $how) {
                foreach ($pages as $page) {
                    if (self::mentions($type, 'link_rewrite' === $field ? str_replace('-', ' ', $page[$field]) : $page[$field])) {
                        $candidates[$page['id']] = $page;
                        if (null === $match) {
                            [$match, $matchedBy] = [$page, $how];
                        }
                    }
                }
            }
            if (null !== $match) {
                unset($candidates[$match['id']]);
            }
            $result[$type] = [
                'found' => null !== $match,
                'matched_by' => $matchedBy,
                'page' => $match,
                'candidates' => array_values(array_map(static fn (array $page): array => ['id' => $page['id'], 'title' => $page['title']], $candidates)),
            ];
        }

        return $result;
    }

    /**
     * What should worry the merchant about one matched (or missing) policy page.
     *
     * @param array{found: bool, matched_by: ?string, page: ?array{id: int, title: string, link_rewrite: string, words: int, active: bool, indexation: bool}, candidates: list<array{id: int, title: string}>} $match
     *
     * @return list<array{code: string, type: string, why: string}>
     */
    public static function warnings(string $type, array $match): array
    {
        $page = $match['page'];
        if (null === $page) {
            return [['code' => 'page_missing', 'type' => $type, 'why' => 'No CMS page of this shop looks like this policy page.']];
        }
        $warnings = [];
        if (!$page['active']) {
            $warnings[] = ['code' => 'page_hidden', 'type' => $type, 'why' => 'The page exists but is not displayed: buyers and crawlers cannot read it.'];
        }
        if (!$page['indexation']) {
            $warnings[] = ['code' => 'page_noindex', 'type' => $type, 'why' => 'The page is not indexable: search and answer engines will not list it.'];
        }
        if ($page['words'] < self::MIN_WORDS) {
            $warnings[] = ['code' => 'page_too_short', 'type' => $type, 'why' => sprintf('The page holds %d words: under %d, it is hardly a policy.', $page['words'], self::MIN_WORDS)];
        }

        return $warnings;
    }

    private static function mentions(string $type, string $text): bool
    {
        $text = ' ' . self::normalize($text);
        foreach (self::KEYWORDS[$type] as $keyword) {
            if (1 === preg_match('/[^a-z0-9]' . preg_quote($keyword, '/') . '/', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lower case, accents removed, anything but letters and digits as a space.
     */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = strtr($text, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae',
        ]);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
    }
}
