<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleParser;
use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleRepository;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PriceRuleParserTest extends TestCase
{
    private PriceRuleRepository&MockObject $rules;
    private PriceRuleParser $parser;

    protected function setUp(): void
    {
        $this->rules = $this->createMock(PriceRuleRepository::class);
        $this->rules->method('currencyId')->willReturnCallback(static fn (string $iso): ?int => 'EUR' === strtoupper($iso) ? 1 : null);
        $this->rules->method('countryId')->willReturnCallback(static fn (string $iso): ?int => 'FR' === strtoupper($iso) ? 8 : null);
        $this->rules->method('groupOnShop')->willReturnCallback(static fn (int $id): bool => 3 === $id);
        $this->rules->method('conditionTargetExists')->willReturnCallback(static fn (string $type, int $id): bool => $id < 100);
        $this->parser = new PriceRuleParser($this->rules);
    }

    public function testParse_Creation_UsesTheDefaultsOfTheForm(): void
    {
        $input = $this->parser->parse(new Args(['name' => 'Soldes', 'reduction' => 10, 'reduction_type' => 'percentage']), 1, null);

        self::assertSame(
            ['Soldes', 1, 0, 0, 0, 1, -1.0, 'percentage', 10.0, true, '', '', []],
            [$input->name, $input->idShop, $input->idCurrency, $input->idCountry, $input->idGroup, $input->fromQuantity, $input->price,
                $input->reductionType, $input->reduction, $input->reductionTax, $input->from, $input->to, $input->conditionGroups]
        );
    }

    public function testParse_Creation_ResolvesCodesDatesAndConditions(): void
    {
        $input = $this->parser->parse(new Args([
            'name' => 'Black Friday',
            'currency' => 'eur',
            'country' => 'FR',
            'group_id' => 3,
            'reduction' => 5,
            'date_from' => '2026-11-27',
            'date_to' => '2026-11-30',
            'conditions' => [[['type' => 'category', 'id' => 4], ['type' => 'manufacturer', 'id' => '2']], [['type' => 'feature', 'id' => 40]]],
        ]), 1, null);

        self::assertSame([1, 8, 3], [$input->idCurrency, $input->idCountry, $input->idGroup]);
        self::assertSame(['2026-11-27 00:00:00', '2026-11-30 23:59:59'], [$input->from, $input->to]);
        self::assertSame([[['type' => 'category', 'id' => 4], ['type' => 'manufacturer', 'id' => 2]], [['type' => 'feature', 'id' => 40]]], $input->conditionGroups);
    }

    public function testParse_Update_KeepsWhatIsNotGivenAndClearsAnEmptyDate(): void
    {
        $current = [
            'name' => 'Soldes', 'id_shop' => 0, 'currency' => 'EUR', 'country' => null, 'id_group' => 3, 'from_quantity' => 2, 'price' => -1.0,
            'reduction_type' => 'amount', 'reduction' => 5.0, 'reduction_tax' => false, 'date_from' => '2026-01-01 00:00:00', 'date_to' => '2026-02-01 00:00:00',
        ];
        $conditions = [[['type' => 'category', 'id' => 4]]];

        $input = $this->parser->parse(new Args(['reduction' => 8, 'date_to' => '']), 1, $current, $conditions);

        self::assertSame(
            ['Soldes', 0, 1, 0, 3, 2, 'amount', 8.0, false, '2026-01-01 00:00:00', '', $conditions],
            [$input->name, $input->idShop, $input->idCurrency, $input->idCountry, $input->idGroup, $input->fromQuantity, $input->reductionType,
                $input->reduction, $input->reductionTax, $input->from, $input->to, $input->conditionGroups]
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidRules')]
    public function testParse_InvalidArguments_AreRefused(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->parser->parse(new Args($arguments + ['name' => 'Soldes', 'reduction' => 10]), 1, null);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidRules(): array
    {
        return [
            'html name' => [['name' => '<b>Soldes</b>'], 'name must be a plain text'],
            'unknown currency' => [['currency' => 'XYZ'], 'No currency "XYZ" on this shop.'],
            'unknown country' => [['country' => 'QQ'], 'Unknown country "QQ".'],
            'group of another shop' => [['group_id' => 9], 'No customer group #9 on this shop.'],
            'percentage above 100' => [['reduction_type' => 'percentage', 'reduction' => 150], 'at most 100'],
            'negative price' => [['price' => -0.5], 'or -1 to keep the price'],
            'nothing changes' => [['reduction' => 0], 'would change nothing'],
            'end before start' => [['date_from' => '2026-12-01', 'date_to' => '2026-11-01'], 'date_to is before date_from.'],
            'conditions as object' => [['conditions' => ['type' => 'category']], 'conditions must be a list of groups'],
            'empty group' => [['conditions' => [[]]], 'conditions[0] must be a list of 1 to 20 conditions.'],
            'unknown type' => [['conditions' => [[['type' => 'product', 'id' => 1]]]], 'conditions[0][0].type must be one of'],
            'unknown target' => [['conditions' => [[['type' => 'supplier', 'id' => 500]]]], 'conditions[0][0]: no supplier of this shop has the id 500.'],
            'id as text' => [['conditions' => [[['type' => 'category', 'id' => 'shoes']]]], 'no category of this shop has the id shoes'],
        ];
    }

    public function testConditions_UnknownTarget_PointsToTheToolThatFindsIt(): void
    {
        try {
            $this->parser->conditions([[['type' => 'attribute', 'id' => 200]]], 1);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertSame('Find it with attribute_group_get.', $e->hint());
        }
    }

    public function testParse_Update_KeepsACurrencyAndGroupTheShopNoLongerHas(): void
    {
        // USD and group 9 are not on the shop any more: a change of the reduction must not widen the rule to every currency or refuse it.
        $current = [
            'name' => 'Soldes US', 'id_shop' => 1, 'id_currency' => 2, 'currency' => 'USD', 'id_country' => 21, 'country' => 'US', 'id_group' => 9,
            'from_quantity' => 1, 'price' => -1.0, 'reduction_type' => 'amount', 'reduction' => 5.0, 'reduction_tax' => true, 'date_from' => null, 'date_to' => null,
        ];

        $input = $this->parser->parse(new Args(['reduction' => 8]), 1, $current);

        self::assertSame([2, 21, 9, 8.0], [$input->idCurrency, $input->idCountry, $input->idGroup, $input->reduction]);
    }
}
