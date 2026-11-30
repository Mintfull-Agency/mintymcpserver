<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\StorePolicies;
use PHPUnit\Framework\TestCase;

final class StorePoliciesTest extends TestCase
{
    public function testMatch_Pages_AreFoundBySettingRoleUrlAndTitle(): void
    {
        $pages = [
            self::page(1, 'Livraison', 'livraison'),
            self::page(2, 'Mentions légales', 'mentions-legales'),
            self::page(3, 'Conditions d\'utilisation', 'conditions-utilisation'),
            self::page(4, 'À propos', 'a-propos'),
            self::page(5, 'Données personnelles', 'donnees'),
            self::page(6, 'Our returns', 'page-6'),
        ];

        $matches = StorePolicies::match($pages, 3, ['LEGAL_NOTICE' => 2]);

        self::assertSame(['setting', 3], [$matches['terms']['matched_by'], $matches['terms']['page']['id'] ?? null]);
        self::assertSame(['role', 2], [$matches['legal_notice']['matched_by'], $matches['legal_notice']['page']['id'] ?? null]);
        self::assertSame(['url', 1], [$matches['shipping']['matched_by'], $matches['shipping']['page']['id'] ?? null]);
        self::assertSame(['title', 6], [$matches['returns']['matched_by'], $matches['returns']['page']['id'] ?? null]);
        self::assertSame(['title', 5], [$matches['privacy']['matched_by'], $matches['privacy']['page']['id'] ?? null]);
    }

    public function testMatch_NoPolicyPage_ReportsItMissing(): void
    {
        $matches = StorePolicies::match([self::page(4, 'À propos', 'a-propos')], 0, []);

        self::assertFalse($matches['terms']['found']);
        self::assertSame([['code' => 'page_missing', 'type' => 'terms', 'why' => 'No CMS page of this shop looks like this policy page.']], StorePolicies::warnings('terms', $matches['terms']));
    }

    public function testMatch_SeveralCandidates_ListsTheOthers(): void
    {
        $matches = StorePolicies::match([self::page(1, 'Livraison', 'livraison'), self::page(7, 'Frais de livraison', 'frais')], 0, []);

        self::assertSame(1, $matches['shipping']['page']['id'] ?? null);
        self::assertSame([['id' => 7, 'title' => 'Frais de livraison']], $matches['shipping']['candidates']);
    }

    public function testWarnings_HiddenThinPage_AreReported(): void
    {
        $match = ['found' => true, 'matched_by' => 'url', 'page' => self::page(1, 'CGV', 'cgv', 12, false, false), 'candidates' => []];

        self::assertSame(['page_hidden', 'page_noindex', 'page_too_short'], array_column(StorePolicies::warnings('terms', $match), 'code'));
    }

    public function testNormalize_AccentsAndPunctuation_AreFlattened(): void
    {
        self::assertSame('conditions generales de vente', StorePolicies::normalize('Conditions Générales  de Vente !'));
    }

    /**
     * @return array{id: int, title: string, link_rewrite: string, words: int, active: bool, indexation: bool}
     */
    private static function page(int $id, string $title, string $rewrite, int $words = 300, bool $active = true, bool $indexation = true): array
    {
        return ['id' => $id, 'title' => $title, 'link_rewrite' => $rewrite, 'words' => $words, 'active' => $active, 'indexation' => $indexation];
    }
}
