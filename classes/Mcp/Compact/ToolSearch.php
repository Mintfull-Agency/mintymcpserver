<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Compact;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;

/**
 * Finds the tools matching a few words, in English or French.
 *
 * Deterministic and dependency-free: every query word (and its synonyms) is compared with the
 * words of the tool name, title and description, whole words weighing more than prefixes and
 * the name more than the description. Equal scores put read-only tools first (looking before
 * changing), then the shorter name, then go by name.
 */
final class ToolSearch
{
    public const DEFAULT_LIMIT = 8;
    public const MAX_LIMIT = 20;

    private const NAME_EXACT = 10;
    private const NAME_PREFIX = 6;
    private const TITLE_EXACT = 6;
    private const TITLE_PREFIX = 3;
    private const DESCRIPTION_EXACT = 3;
    private const DESCRIPTION_PREFIX = 1;
    private const ALL_WORDS_BONUS = 4;

    private const STOP_WORDS = [
        'a', 'an', 'the', 'of', 'for', 'to', 'in', 'on', 'and', 'or', 'with', 'my', 'all', 'by', 'from', 'is', 'are', 'me', 'i', 'please', 'tool', 'tools',
        'le', 'la', 'les', 'l', 'un', 'une', 'de', 'des', 'du', 'd', 'et', 'ou', 'en', 'au', 'aux', 'pour', 'par', 'sur', 'dans', 'avec', 'mon', 'ma', 'mes', 'ce', 'cette', 'ces', 'qui', 'que', 'je', 'moi', 'stp', 'outil', 'outils',
    ];

    /**
     * Groups of words meaning the same thing (normalised like the tool texts before use).
     */
    private const SYNONYMS = [
        ['order', 'commande', 'achat', 'purchase'],
        ['product', 'produit', 'article', 'item', 'reference'],
        ['catalog', 'catalogue'],
        ['customer', 'client', 'acheteur', 'buyer', 'shopper'],
        ['stock', 'inventory', 'inventaire', 'quantity', 'quantite'],
        ['category', 'categorie', 'rayon'],
        ['cart', 'panier', 'basket'],
        ['rule', 'voucher', 'coupon', 'promo', 'promotion', 'discount', 'reduction', 'remise', 'bon', 'solde', 'rabais'],
        ['price', 'prix', 'tarif', 'pricing'],
        ['address', 'adresse'],
        ['brand', 'marque', 'manufacturer', 'fabricant'],
        ['supplier', 'fournisseur'],
        ['carrier', 'transporteur', 'shipping', 'livraison', 'delivery'],
        ['cms', 'page', 'content', 'contenu'],
        ['stat', 'statistic', 'statistique', 'sale', 'vente', 'revenue', 'chiffre', 'report', 'rapport'],
        ['seo', 'referencement', 'meta'],
        ['translation', 'traduction', 'translate', 'traduire', 'language', 'langue'],
        ['image', 'photo', 'picture', 'visuel'],
        ['feature', 'caracteristique'],
        ['attribute', 'attribut', 'combination', 'declinaison', 'variant'],
        ['tax', 'taxe', 'tva', 'vat'],
        ['status', 'state', 'statut', 'etat'],
        ['awaiting', 'pending', 'waiting', 'attente', 'attendre'],
        ['top', 'best', 'meilleur', 'bestseller'],
        ['low', 'faible', 'rupture', 'shortage'],
        ['day', 'today', 'daily', 'jour', 'aujourd', 'quotidien'],
        ['month', 'monthly', 'mois', 'mensuel'],
        ['email', 'mail', 'courriel'],
        ['thread', 'conversation', 'discussion', 'ticket'],
        ['message', 'messagerie'],
        ['reply', 'answer', 'respond', 'repondre', 'reponse'],
        ['search', 'find', 'list', 'chercher', 'rechercher', 'trouver', 'lister', 'liste'],
        ['get', 'read', 'show', 'view', 'detail', 'lire', 'voir', 'afficher', 'consulter'],
        ['create', 'add', 'new', 'creer', 'ajouter', 'nouveau', 'nouvelle', 'generer'],
        ['update', 'edit', 'modify', 'change', 'set', 'modifier', 'changer', 'mettre', 'editer'],
        ['delete', 'remove', 'supprimer', 'effacer', 'retirer'],
        ['cancel', 'annuler'],
        ['refund', 'rembourser', 'remboursement'],
        ['invoice', 'facture', 'facturation'],
        ['payment', 'paiement', 'reglement'],
        ['tracking', 'suivi'],
        ['return', 'retour', 'rma'],
        ['merchandise', 'marchandise'],
        ['review', 'avis', 'comment', 'commentaire', 'rating', 'evaluation'],
        ['moderate', 'moderation', 'moderer', 'approve', 'approuver', 'validate', 'valider', 'publish', 'publier'],
        ['abuse', 'abusive', 'abusif', 'signalement', 'signaler', 'reported', 'flagged'],
        ['country', 'pays'],
        ['context', 'contexte', 'shop', 'boutique', 'magasin'],
    ];

    /**
     * French words ending in s or x in the singular: cutting the last letter would make them other
     * words ("mois" a stop word, "pays" a prefix of "payment", "temps" of "template", "cours" of "courier").
     */
    private const INVARIANT_WORDS = ['mois', 'pays', 'prix', 'temps', 'cours', 'fois', 'avis', 'colis', 'frais', 'poids'];

    private const ACCENTS = [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
        'ÿ' => 'y', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae',
    ];

    /**
     * @param list<ToolDefinition> $tools candidate tools, already limited to what the caller may use
     *
     * @return list<array{tool: ToolDefinition, score: int}> best first; every tool (read-only first) when the query has no usable word
     */
    public function search(string $query, array $tools, int $limit = self::DEFAULT_LIMIT): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $words = self::queryWords($query);

        $results = [];
        foreach ($tools as $tool) {
            $score = [] === $words ? 0 : $this->score($words, $tool);
            if ([] === $words || $score > 0) {
                $results[] = ['tool' => $tool, 'score' => $score];
            }
        }

        usort($results, static fn (array $a, array $b): int => self::sortKey($b['score'], $a['tool']) <=> self::sortKey($a['score'], $b['tool']));

        return array_slice($results, 0, $limit);
    }

    /**
     * @param list<list<string>> $words each query word with its synonyms
     */
    public function score(array $words, ToolDefinition $tool): int
    {
        $name = self::words(str_replace('_', ' ', $tool->name));
        $title = self::words($tool->title);
        $description = self::words($tool->description);

        $total = 0;
        $matched = 0;
        foreach ($words as $alternatives) {
            $best = 0;
            foreach ($alternatives as $term) {
                // A word found in the name, the title and the description says more than one found once.
                $best = max(
                    $best,
                    self::match($term, $name, self::NAME_EXACT, self::NAME_PREFIX)
                    + self::match($term, $title, self::TITLE_EXACT, self::TITLE_PREFIX)
                    + self::match($term, $description, self::DESCRIPTION_EXACT, self::DESCRIPTION_PREFIX)
                );
            }
            $total += $best;
            if ($best > 0) {
                ++$matched;
            }
        }

        if ($matched > 1 && $matched === count($words)) {
            $total += self::ALL_WORDS_BONUS * $matched;
        }

        return $total;
    }

    /**
     * The words of a query, stop words removed, each with its synonyms.
     *
     * @return list<list<string>>
     */
    public static function queryWords(string $query): array
    {
        $result = [];
        foreach (self::words($query) as $word) {
            if (in_array($word, self::STOP_WORDS, true) || isset($result[$word])) {
                continue;
            }
            $alternatives = [$word];
            foreach (self::synonymGroups() as $group) {
                if (in_array($word, $group, true)) {
                    $alternatives = array_values(array_unique(array_merge($alternatives, $group)));
                }
            }
            $result[$word] = $alternatives;
        }

        // A query is a handful of words: more is noise (and work).
        return array_slice(array_values($result), 0, 12);
    }

    /**
     * Lower case, accents removed, split on anything but letters and digits, plurals made singular.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $text = strtr(mb_strtolower(mb_substr($text, 0, 2000)), self::ACCENTS);
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', $text) ?: [] as $word) {
            if ('' !== $word) {
                $words[] = self::singular($word);
            }
        }

        return $words;
    }

    /**
     * @return array{int, int, int, string} compared in this order; the score is passed swapped to sort it descending
     */
    private static function sortKey(int $score, ToolDefinition $tool): array
    {
        return [$score, $tool->readOnly ? 0 : 1, substr_count($tool->name, '_'), $tool->name];
    }

    /**
     * @return list<list<string>>
     */
    private static function synonymGroups(): array
    {
        return array_map(
            static fn (array $group): array => array_values(array_unique(array_map([self::class, 'singular'], $group))),
            self::SYNONYMS
        );
    }

    private static function singular(string $word): string
    {
        if (in_array($word, self::INVARIANT_WORDS, true)) {
            return $word;
        }
        $length = strlen($word);
        if ($length > 4 && str_ends_with($word, 'ies')) {
            return substr($word, 0, -3) . 'y';
        }
        if ($length > 3 && (str_ends_with($word, 's') || str_ends_with($word, 'x')) && !str_ends_with($word, 'ss')) {
            return substr($word, 0, -1);
        }

        return $word;
    }

    /**
     * @param list<string> $haystack
     */
    private static function match(string $term, array $haystack, int $exact, int $prefix): int
    {
        if (in_array($term, $haystack, true)) {
            return $exact;
        }
        if (strlen($term) < 3) {
            return 0;
        }
        foreach ($haystack as $word) {
            if (str_starts_with($word, $term)) {
                return $prefix;
            }
        }

        return 0;
    }
}
