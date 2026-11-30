<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Translation;

use Mintfull\MintyMcpServer\Security\Capability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the French interface: every translatable string of the module has a French entry in
 * bin/translations*.json, and the compiled XLIFF (what PrestaShop actually reads) holds every entry.
 * Run `python3 bin/build-translations.py` after changing a JSON file.
 */
final class TranslationCatalogueTest extends TestCase
{
    private const ADMIN = 'Modules.Mintymcpserver.Admin';
    private const SHOP = 'Modules.Mintymcpserver.Shop';

    /** Exceptions whose message is a translation key, translated by the code that catches them. */
    private const CAUGHT_MESSAGES = [
        'TokenIssueException' => self::ADMIN,
        'PhotoRejected' => self::ADMIN,
        'LoginFailedException' => self::SHOP,
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCatalogues(): iterable
    {
        yield 'back office' => ['translations.fr.json', 'ModulesMintymcpserverAdmin.fr-FR.xlf'];
        yield 'login page' => ['translations.shop.fr.json', 'ModulesMintymcpserverShop.fr-FR.xlf'];
    }

    #[DataProvider('provideCatalogues')]
    public function testXliff_EveryJsonKey_IsCompiled(string $json, string $xliff): void
    {
        $document = new \DOMDocument();
        self::assertTrue($document->load(self::root() . '/translations/fr-FR/' . $xliff), $xliff . ' is not valid XML.');

        $compiled = [];
        foreach ($document->getElementsByTagName('trans-unit') as $unit) {
            $source = $unit->getElementsByTagName('source')->item(0);
            $target = $unit->getElementsByTagName('target')->item(0);
            if (null !== $source && null !== $target) {
                $compiled[$source->textContent] = $target->textContent;
            }
        }

        $missing = [];
        foreach (self::catalogue($json) as $source => $target) {
            if (($compiled[$source] ?? null) !== $target) {
                $missing[] = $source;
            }
        }

        self::assertSame([], $missing, 'Run python3 bin/build-translations.py: these entries are missing or outdated in ' . $xliff . '.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDomains(): iterable
    {
        yield 'back office' => [self::ADMIN];
        yield 'login page' => [self::SHOP];
    }

    #[DataProvider('provideDomains')]
    public function testSources_EveryTranslatedString_HasAFrenchEntry(string $domain): void
    {
        $catalogue = self::catalogue(self::ADMIN === $domain ? 'translations.fr.json' : 'translations.shop.fr.json');
        $strings = self::sourceStrings()[$domain] ?? [];
        self::assertNotEmpty($strings, 'No translatable string found: the extraction is broken.');

        $missing = [];
        foreach ($strings as $string => $where) {
            if (!array_key_exists($string, $catalogue)) {
                $missing[] = $string . '  (' . $where . ')';
            }
        }
        sort($missing);

        self::assertSame([], $missing, 'Add these strings to the French JSON of ' . $domain . ', then run python3 bin/build-translations.py.');
    }

    #[DataProvider('provideCatalogues')]
    public function testCatalogue_FrenchTexts_FollowTheHouseStyle(string $json): void
    {
        $offending = [];
        foreach (self::catalogue($json) as $source => $target) {
            // One word per thing in French: "connexion" or "clé d'accès", never the technical word; no em dash.
            if (1 === preg_match('/\b(tokens?|jetons?|capacités?)\b|—/iu', $target)) {
                $offending[] = $target;
            }
        }

        self::assertSame([], $offending);
    }

    /** French entries that are rightly the English text: names and words spelt the same. */
    private const SAME_IN_FRENCH = ['Minty MCP Server'];

    #[DataProvider('provideCatalogues')]
    public function testCatalogue_FrenchTexts_AreNotTheEnglishCopied(string $json): void
    {
        $untranslated = [];
        foreach (self::catalogue($json) as $source => $target) {
            // One word ("Date", "Photos") may be the same in both languages; a sentence may not.
            $words = preg_split('/\s+/', trim((string) preg_replace('/%[a-z_]+%/', '', $source))) ?: [];
            if ($source === $target && count($words) > 1 && !in_array($source, self::SAME_IN_FRENCH, true)) {
                $untranslated[] = $source;
            }
        }

        self::assertSame([], $untranslated, 'These entries still hold the English text.');
    }

    /**
     * Every translated string of the module, by domain, with the first place it was found.
     *
     * @return array<string, array<string, string>>
     */
    private static function sourceStrings(): array
    {
        $strings = [self::ADMIN => [], self::SHOP => []];
        $add = static function (string $domain, string $string, string $where) use (&$strings): void {
            if (isset($strings[$domain]) && '' !== $string && !isset($strings[$domain][$string])) {
                $strings[$domain][$string] = $where;
            }
        };

        foreach (self::files(['views/templates/admin'], 'twig') as $file) {
            $code = (string) file_get_contents($file);
            $default = 1 === preg_match("/trans_default_domain\\s+'([^']+)'/", $code, $m) ? $m[1] : self::ADMIN;
            // 'Text'|trans or 'Text'|trans({...}) or 'Text'|trans({...}, 'Domain')
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'\\s*\\|\\s*trans\\b(\\((?:[^()]|\\([^()]*\\))*\\))?/", $code, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $domain = isset($match[2]) && 1 === preg_match("/,\\s*'([^']+)'\\s*\\)$/", $match[2], $d) ? $d[1] : $default;
                $add($domain, stripcslashes($match[1]), self::relative($file));
            }
        }

        foreach (self::files(['views/templates/front'], 'tpl') as $file) {
            preg_match_all("/\\{l\\s+s='((?:[^'\\\\]|\\\\.)*)'\\s+d='([^']+)'/", (string) file_get_contents($file), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $add($match[2], stripcslashes($match[1]), self::relative($file));
            }
        }

        $phpFiles = array_merge(self::files(['classes', 'controllers'], 'php'), [self::root() . '/mintymcpserver.php']);
        foreach ($phpFiles as $file) {
            $code = (string) file_get_contents($file);
            $ownDomain = 1 === preg_match("/const DOMAIN = '([^']+)'/", $code, $m) ? $m[1] : null;
            foreach (self::transCalls($code) as [$string, $arguments]) {
                $domain = 1 === preg_match("/'(Modules\\.Mintymcpserver\\.[A-Za-z]+)'\\s*$/", $arguments, $d) ? $d[1]
                    : (str_ends_with(rtrim($arguments), 'self::DOMAIN') ? $ownDomain : null);
                if (null !== $domain) {
                    $add($domain, $string, self::relative($file));
                }
            }
            // Messages translated where they are caught.
            foreach (self::CAUGHT_MESSAGES as $exception => $domain) {
                preg_match_all('/new ' . $exception . "\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $code, $matches);
                foreach ($matches[1] as $string) {
                    $add($domain, stripcslashes($string), self::relative($file));
                }
            }
        }

        foreach (Capability::cases() as $capability) {
            $add(self::ADMIN, $capability->label(), 'Capability::label()');
        }

        return $strings;
    }

    /**
     * ->trans('literal', ...) calls: the literal and the rest of the arguments, read with a small
     * scanner because the parameters may hold nested calls and strings with parentheses.
     *
     * @return list<array{string, string}>
     */
    private static function transCalls(string $code): array
    {
        $calls = [];
        $offset = 0;
        while (1 === preg_match("/->trans\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $code, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $match[0][1] + strlen($match[0][0]);
            $depth = 1;
            $quote = null;
            $end = $start;
            for ($length = strlen($code); $end < $length && $depth > 0; ++$end) {
                $char = $code[$end];
                if (null !== $quote) {
                    if ('\\' === $char) {
                        ++$end;
                    } elseif ($char === $quote) {
                        $quote = null;
                    }
                } elseif ('\'' === $char || '"' === $char) {
                    $quote = $char;
                } elseif ('(' === $char) {
                    ++$depth;
                } elseif (')' === $char) {
                    --$depth;
                }
            }
            $calls[] = [str_replace("\\'", "'", $match[1][0]), substr($code, $start, max(0, $end - $start - 1))];
            $offset = $start;
        }

        return $calls;
    }

    /**
     * @return array<string, string>
     */
    private static function catalogue(string $json): array
    {
        $pairs = json_decode((string) file_get_contents(self::root() . '/bin/' . $json), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($pairs);

        return $pairs;
    }

    /**
     * @param list<string> $directories
     *
     * @return list<string>
     */
    private static function files(array $directories, string $extension): array
    {
        $files = [];
        foreach ($directories as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === $extension) {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);

        return $files;
    }

    private static function relative(string $file): string
    {
        return substr($file, strlen(self::root()) + 1);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
