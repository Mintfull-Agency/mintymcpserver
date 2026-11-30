<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Support\PersonalDataMasker;
use PHPUnit\Framework\TestCase;

final class PersonalDataMaskerTest extends TestCase
{
    public function testEmail_Standard_KeepsFirstLettersAndTld(): void
    {
        self::assertSame('j***@e***.com', PersonalDataMasker::email('jane.doe@example.com'));
    }

    public function testFullName_Masked_KeepsFirstNameAndInitial(): void
    {
        self::assertSame('Jane D.', PersonalDataMasker::fullName('Jane', 'doe', false));
        self::assertSame('Jane Doe', PersonalDataMasker::fullName('Jane', 'Doe', true));
    }
}
