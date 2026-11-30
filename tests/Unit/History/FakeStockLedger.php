<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\StockLedger;

/**
 * Stock lines kept in FakeShopObjects, moved as StockGateway and the core do: the line is named to
 * the recording, written through the update hook, and the total line of a product with
 * combinations follows (StockAvailable::postSave()).
 */
final class FakeStockLedger implements StockLedger
{
    /** @var list<array{0: int, 1: int, 2: int, 3: int, 4: int}> product, combination, delta, shop, employee */
    public array $moves = [];

    /** @var array<string, string> refusal by "id_product:id_product_attribute" */
    public array $refusals = [];

    /** @var list<int> */
    public array $shared = [];

    public bool $employeeManagesTheShops = true;

    public function __construct(private readonly FakeShopObjects $shop)
    {
    }

    public function quantity(int $idProduct, int $idProductAttribute, int $idShop): ?int
    {
        $line = $this->line($idProduct, $idProductAttribute);

        return null === $line ? null : $line->quantity;
    }

    public function refusal(int $idProduct, int $idProductAttribute, int $idShop): ?string
    {
        return $this->refusals[$idProduct . ':' . $idProductAttribute] ?? null;
    }

    public function sharedWith(int $idShop): array
    {
        return $this->shared;
    }

    public function mayMove(int $idShop, int $idEmployee): bool
    {
        return $this->employeeManagesTheShops;
    }

    public function move(int $idProduct, int $idProductAttribute, int $delta, int $idShop, int $idEmployee): bool
    {
        $this->moves[] = [$idProduct, $idProductAttribute, $delta, $idShop, $idEmployee];
        ChangeCapture::active()?->stockWillMove($idProduct, $idProductAttribute, $idShop);
        $line = $this->line($idProduct, $idProductAttribute);
        if (null === $line) {
            throw new \RuntimeException('No stock line.');
        }
        $this->write($line, $line->quantity + $delta);
        if ($idProductAttribute > 0) {
            $total = $this->line($idProduct, 0);
            if (null !== $total) {
                $sum = 0;
                foreach ($this->shop->objects['StockAvailable'] ?? [] as $other) {
                    if ($other instanceof \StockAvailable && $other->id_product === $idProduct && $other->id_product_attribute > 0) {
                        $sum += $other->quantity;
                    }
                }
                $this->write($total, $sum);
            }
        }

        return true;
    }

    private function write(\StockAvailable $line, int $quantity): void
    {
        // As ObjectModel::update() runs actionObjectUpdateBefore.
        ChangeCapture::active()?->objectWillChange($line);
        $line->quantity = $quantity;
        $this->shop->put($line);
    }

    private function line(int $idProduct, int $idProductAttribute): ?\StockAvailable
    {
        foreach ($this->shop->objects['StockAvailable'] ?? [] as $line) {
            if ($line instanceof \StockAvailable && $line->id_product === $idProduct && $line->id_product_attribute === $idProductAttribute) {
                return clone $line;
            }
        }

        return null;
    }
}
