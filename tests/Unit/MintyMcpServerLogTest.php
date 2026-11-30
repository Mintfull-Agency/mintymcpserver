<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class MintyMcpServerLogTest extends TestCase
{
    /**
     * ObjectModel stores a TYPE_STRING through pSQL() without htmlOK, which strips the tags:
     * the audit log would then lose the <script> or onerror= that a refused call carried.
     */
    public function testDefinition_MessageAndArguments_KeepTheTags(): void
    {
        $fields = \MintyMcpServerLog::$definition['fields'];

        foreach (['message', 'arguments'] as $field) {
            self::assertSame(\ObjectModel::TYPE_HTML, $fields[$field]['type'], $field);
            // isCleanHtml would run the purifier on save and refuse the very calls worth logging.
            self::assertSame('isString', $fields[$field]['validate'], $field);
        }
    }
}
