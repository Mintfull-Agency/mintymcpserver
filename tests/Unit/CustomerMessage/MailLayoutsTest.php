<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\CustomerMessage\MailLayouts;
use Mintfull\MintyMcpServer\CustomerMessage\MessageType;
use PHPUnit\Framework\TestCase;

/**
 * Install and upgrade build a template only where mails/<iso>/ has none: the shipped French files
 * must never be replaced by a build made before the module translations are loaded.
 */
final class MailLayoutsTest extends TestCase
{
    public function testExists_ShippedLanguages_AreKept(): void
    {
        foreach (['en', 'fr'] as $iso) {
            foreach (MessageType::templates() as $name) {
                self::assertTrue(MailLayouts::exists($iso, $name), sprintf('mails/%s/%s is shipped: generate() must leave it', $iso, $name));
            }
        }
    }

    public function testExists_LanguageWithoutFile_IsBuilt(): void
    {
        $root = sys_get_temp_dir() . '/mintymcpserver-mail-layouts-' . bin2hex(random_bytes(4));
        mkdir($root . '/mails/de', 0775, true);
        try {
            self::assertFalse(MailLayouts::exists('de', 'mintymcpserver_goodwill', $root));

            file_put_contents($root . '/mails/de/mintymcpserver_goodwill.txt', 'Hallo');
            self::assertTrue(MailLayouts::exists('de', 'mintymcpserver_goodwill', $root));
        } finally {
            if (is_file($root . '/mails/de/mintymcpserver_goodwill.txt')) {
                unlink($root . '/mails/de/mintymcpserver_goodwill.txt');
            }
            rmdir($root . '/mails/de');
            rmdir($root . '/mails');
            rmdir($root);
        }
    }
}
