<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

use Mintfull\MintyMcpServer\CatalogStructure\AllShopsContext;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Writes carriers through the core, as the carrier page of the back office: Carrier,
 * RangeWeight / RangePrice and the Carrier helpers (zones, groups, tax rules group, delivery
 * prices), so that validation and the actionObject* hooks run.
 *
 * The shared settings are written in the "all shops" context, as AdminCarrierWizardController
 * (multishop_context = CONTEXT_ALL) and the PrestaShop 9 carrier commands do: the carrier row, its
 * zones, groups and grid are the same for every shop. The transit time and the tax rules group are
 * stored per shop (CarrierState::PER_SHOP) and read for one shop: they are written for the shop of
 * the call only, so that the other shops keep theirs and the history holds every value it changes.
 */
class CarrierWriter
{
    /** ObjectModel property => tool argument, for the validation messages. */
    private const ARGUMENTS = [
        'name' => 'name',
        'delay' => 'delay',
        'url' => 'tracking_url',
        'grade' => 'grade',
        'max_width' => 'max_width',
        'max_height' => 'max_height',
        'max_depth' => 'max_depth',
        'max_weight' => 'max_weight',
    ];

    public function __construct(private readonly CarrierReader $reader)
    {
    }

    /**
     * Runs the writes of one edit in a transaction: when a write fails after the carrier was
     * copied to a new version (old row set aside, default carrier moved), everything is rolled back
     * and the error is reported with nothing changed.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    public function atomically(callable $call): mixed
    {
        $db = \Db::getInstance();
        if (!$db->execute('START TRANSACTION')) {
            throw new \RuntimeException('The carrier could not be saved: no transaction could be started.');
        }
        try {
            $result = $call();
        } catch (\Throwable $e) {
            $db->execute('ROLLBACK');
            \Carrier::resetStaticCache();

            throw $e;
        }
        if (!$db->execute('COMMIT')) {
            throw new \RuntimeException('The carrier could not be saved: the transaction could not be committed.');
        }

        return $result;
    }

    /**
     * Copies a carrier to a new version, as CarrierRepository::getEditableOrNewVersion() of
     * PrestaShop 9 (and the duplicate of the PrestaShop 8 carrier form): new row with the same
     * id_reference, position, texts, shops, zones, groups, tax rules groups, ranges and costs and
     * logo; the old row gets deleted = 1 and stays for the orders placed with it. The default
     * carrier follows the new version, in every settings scope that pointed to the old one.
     *
     * @return int the id of the new version
     */
    public function copyVersion(int $idCarrier, int $idShop): int
    {
        return AllShopsContext::run($idShop, function () use ($idCarrier): int {
            $old = new \Carrier($idCarrier);
            if (!\Validate::isLoadedObject($old)) {
                throw new \RuntimeException(sprintf('Carrier %d could not be loaded.', $idCarrier));
            }
            $defaultScopes = $this->reader->defaultCarrierScopes($idCarrier);
            $groups = array_map(static fn (array $row): int => (int) $row['id_group'], (array) $old->getGroups());

            $new = $old->duplicateObject();
            if (!$new instanceof \Carrier || !\Validate::isLoadedObject($new)) {
                throw new \RuntimeException(sprintf('Carrier %d could not be copied to a new version.', $idCarrier));
            }
            $old->deleted = true;
            $old->setFieldsToUpdate(['deleted' => true]);
            if (!$old->update()) {
                throw new \RuntimeException(sprintf('Carrier %d could not be set aside after its copy %d.', $idCarrier, (int) $new->id));
            }
            // Ranges, costs, zones, tax rules groups, reference, logo; the default carrier of all shops.
            $new->copyCarrierData($idCarrier);
            // Only the column copyCarrierData() sets on the object: $new holds the texts of the context
            // shop, a full update() here would write them on every shop (duplicateObject() copied each).
            $new->setFieldsToUpdate(['id_reference' => true]);
            if (!$new->update()) {
                throw new \RuntimeException(sprintf('The new version %d of carrier %d could not be saved.', (int) $new->id, $idCarrier));
            }
            $new->setGroups($groups);
            foreach ($defaultScopes as $scope) {
                // copyCarrierData() only moves the value for all shops: the shops and groups that have their own follow too.
                if (null !== $scope['id_shop'] || null !== $scope['id_shop_group']) {
                    \Configuration::updateValue('PS_CARRIER_DEFAULT', (int) $new->id, false, $scope['id_shop_group'], $scope['id_shop']);
                }
            }

            return (int) $new->id;
        });
    }

    /**
     * Runs the validation of the core on the carrier columns $target changes, without saving:
     * called before a new version is created, so that a refused value leaves nothing behind.
     *
     * @param array<string, mixed> $target
     * @param list<string> $changed
     *
     * @throws \Mintfull\MintyMcpServer\Exception\InvalidArgumentsException
     */
    public function validate(int $idCarrier, int $idShop, array $target, array $changed): void
    {
        $this->assertOnShop($idCarrier, $idShop, array_values(array_intersect($changed, CarrierState::PER_SHOP)));
        $probe = new \Carrier($idCarrier);
        if (!\Validate::isLoadedObject($probe)) {
            throw new \RuntimeException(sprintf('Carrier %d could not be loaded.', $idCarrier));
        }
        $fields = $this->carrierFields($probe, $target, $changed);
        if ([] !== $fields) {
            ObjectValidator::assertValid($probe, self::ARGUMENTS, 'Fix the value and call again. Nothing was saved.', $fields);
        }
    }

    /**
     * Writes the settings of $target that differ from $current on this carrier version.
     *
     * @param array<string, mixed> $current CarrierState of $idCarrier now
     * @param array<string, mixed> $target CarrierState to reach
     * @param list<string> $changed CarrierState::changedKeys($current, $target)
     */
    public function write(int $idCarrier, int $idShop, array $current, array $target, array $changed): void
    {
        $perShop = array_values(array_intersect($changed, CarrierState::PER_SHOP));
        $this->assertOnShop($idCarrier, $idShop, $perShop);
        $changed = array_values(array_diff($changed, CarrierState::PER_SHOP));
        AllShopsContext::run($idShop, function () use ($idCarrier, $current, $target, $changed): void {
            $carrier = new \Carrier($idCarrier);
            if (!\Validate::isLoadedObject($carrier)) {
                throw new \RuntimeException(sprintf('Carrier %d could not be loaded.', $idCarrier));
            }
            $fields = $this->carrierFields($carrier, $target, $changed);
            if ([] !== $fields) {
                ObjectValidator::assertValid($carrier, self::ARGUMENTS, 'Fix the value and call again.', $fields);
                $carrier->setFieldsToUpdate($fields);
                if (!$carrier->update()) {
                    throw new \RuntimeException(sprintf('Carrier %d could not be saved.', $idCarrier));
                }
            }
            if (in_array('zones', $changed, true)) {
                foreach (array_diff($current['zones'], $target['zones']) as $idZone) {
                    if (!$carrier->deleteZone((int) $idZone)) {
                        throw new \RuntimeException(sprintf('Zone %d could not be removed from carrier %d.', $idZone, $idCarrier));
                    }
                }
                foreach (array_diff($target['zones'], $current['zones']) as $idZone) {
                    // Adds a cost of 0 for the zone in every range: the grid below, when given, replaces it.
                    if (!$carrier->addZone((int) $idZone)) {
                        throw new \RuntimeException(sprintf('Zone %d could not be added to carrier %d.', $idZone, $idCarrier));
                    }
                }
            }
            if (in_array('groups', $changed, true) && !$carrier->setGroups($target['groups'])) {
                throw new \RuntimeException(sprintf('The customer groups of carrier %d could not be saved.', $idCarrier));
            }
            if (in_array('ranges', $changed, true) || (in_array('billing', $changed, true) && [] !== $target['ranges'])) {
                $this->replaceGrid($carrier, $target['billing'], $target['ranges'], $target['zones']);
            }
            \Carrier::resetStaticCache();
        });
        if ([] !== $perShop) {
            $this->writePerShop($idCarrier, $idShop, $target, $perShop);
        }
    }

    /**
     * The settings stored per shop can only be set on a shop the carrier is offered on: writing
     * them elsewhere would add the carrier to that shop.
     *
     * @param list<string> $perShop
     */
    private function assertOnShop(int $idCarrier, int $idShop, array $perShop): void
    {
        if ([] !== $perShop && !in_array($idShop, $this->reader->shops($idCarrier), true)) {
            throw new ConflictException(
                sprintf('Carrier %d is not offered on this shop (#%d): its transit time and tax rules group are set per shop.', $idCarrier, $idShop),
                'Call again from a shop the carrier is offered on.'
            );
        }
    }

    /**
     * Writes the transit time and the tax rules group of one shop, in the context of that shop
     * (AllShopsContext::run() has put it back): ObjectModel::update() writes the texts of
     * $carrier->id_shop_list only, setTaxRulesGroup() the shops of the context.
     *
     * @param array<string, mixed> $target
     * @param list<string> $perShop the CarrierState::PER_SHOP settings that changed
     */
    private function writePerShop(int $idCarrier, int $idShop, array $target, array $perShop): void
    {
        \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
        $carrier = new \Carrier($idCarrier);
        if (!\Validate::isLoadedObject($carrier)) {
            throw new \RuntimeException(sprintf('Carrier %d could not be loaded.', $idCarrier));
        }
        if (in_array('delay', $perShop, true)) {
            $fields = $this->carrierFields($carrier, $target, ['delay']);
            ObjectValidator::assertValid($carrier, self::ARGUMENTS, 'Fix the value and call again.', $fields);
            $carrier->id_shop_list = [$idShop];
            $carrier->setFieldsToUpdate($fields);
            if (!$carrier->update()) {
                throw new \RuntimeException(sprintf('The transit time of carrier %d could not be saved.', $idCarrier));
            }
        }
        if (in_array('id_tax_rules_group', $perShop, true) && !$carrier->setTaxRulesGroup((int) $target['id_tax_rules_group'])) {
            throw new \RuntimeException(sprintf('The tax rules group of carrier %d could not be saved.', $idCarrier));
        }
        \Carrier::resetStaticCache();
    }

    /**
     * Runs actionCarrierUpdate as the carrier form does after a save: carrier modules use it to
     * follow a carrier to its new version.
     */
    public function carrierUpdated(int $idPrevious, int $idCarrier): void
    {
        \Hook::exec('actionCarrierUpdate', ['id_carrier' => $idPrevious, 'carrier' => new \Carrier($idCarrier)]);
    }

    /**
     * Sets the carrier columns that changed and returns them, ObjectModel::setFieldsToUpdate() style.
     *
     * @param array<string, mixed> $target
     * @param list<string> $changed
     *
     * @return array<string, true|array<int, true>>
     */
    private function carrierFields(\Carrier $carrier, array $target, array $changed): array
    {
        $fields = [];
        $columns = [
            'name' => static fn (array $t): string => (string) $t['name'],
            'url' => static fn (array $t): string => (string) $t['url'],
            'active' => static fn (array $t): bool => (bool) $t['active'],
            'is_free' => static fn (array $t): bool => (bool) $t['is_free'],
            'shipping_handling' => static fn (array $t): bool => (bool) $t['shipping_handling'],
            'grade' => static fn (array $t): int => (int) $t['grade'],
            'max_width' => static fn (array $t): int => (int) $t['max_width'],
            'max_height' => static fn (array $t): int => (int) $t['max_height'],
            'max_depth' => static fn (array $t): int => (int) $t['max_depth'],
            'max_weight' => static fn (array $t): float => (float) $t['max_weight'],
        ];
        foreach ($columns as $property => $value) {
            if (in_array($property, $changed, true)) {
                self::assign($carrier, $property, $value($target));
                $fields[$property] = true;
            }
        }
        if (in_array('billing', $changed, true)) {
            $carrier->shipping_method = CarrierState::BILLING_PRICE === $target['billing'] ? CarrierReader::METHOD_PRICE : CarrierReader::METHOD_WEIGHT;
            $fields['shipping_method'] = true;
        }
        if (in_array('out_of_range', $changed, true)) {
            $carrier->range_behavior = CarrierState::OUT_OF_RANGE_DISABLED === $target['out_of_range'];
            $fields['range_behavior'] = true;
        }
        if (in_array('delay', $changed, true)) {
            $delay = is_array($carrier->delay) ? $carrier->delay : [];
            $languages = [];
            foreach ($target['delay'] as $idLang => $text) {
                $delay[(int) $idLang] = (string) $text;
                $languages[(int) $idLang] = true;
            }
            self::assign($carrier, 'delay', $delay);
            $fields['delay'] = $languages;
        }

        return $fields;
    }

    /**
     * Replaces the grid of the carrier for every shop, as SetCarrierRangesCommand: the costs
     * written for all shops are removed with the ranges no cost uses any more, then each range is
     * created (RangeWeight / RangePrice::add() gives it a cost of 0 in every zone) and priced.
     *
     * @param list<array{from: float, to: float, prices: array<int, float>}> $ranges
     * @param list<int> $zones
     */
    private function replaceGrid(\Carrier $carrier, string $billing, array $ranges, array $zones): void
    {
        $table = CarrierReader::rangeTable($billing);
        // Context "all shops": only the rows without a shop and a shop group.
        if (!$carrier->deleteDeliveryPrice($table)) {
            throw new \RuntimeException(sprintf('The costs of carrier %d could not be removed.', (int) $carrier->id));
        }
        foreach ($this->reader->rangeIds((int) $carrier->id, $billing) as $range) {
            if (0 === $range['used']) {
                $object = CarrierState::BILLING_PRICE === $billing ? new \RangePrice($range['id']) : new \RangeWeight($range['id']);
                if (\Validate::isLoadedObject($object) && !$object->delete()) {
                    throw new \RuntimeException(sprintf('Range %d of carrier %d could not be removed.', $range['id'], (int) $carrier->id));
                }
            }
        }
        foreach ($ranges as $range) {
            $object = CarrierState::BILLING_PRICE === $billing ? new \RangePrice() : new \RangeWeight();
            $object->id_carrier = (int) $carrier->id;
            $object->delimiter1 = $range['from'];
            $object->delimiter2 = $range['to'];
            if (!$object->add()) {
                throw new \RuntimeException(sprintf('The range %s-%s of carrier %d could not be created.', $range['from'], $range['to'], (int) $carrier->id));
            }
            $prices = [];
            foreach ($range['prices'] as $idZone => $price) {
                if (!in_array((int) $idZone, $zones, true)) {
                    continue;
                }
                $prices[] = [
                    'id_range_price' => CarrierState::BILLING_PRICE === $billing ? (int) $object->id : null,
                    'id_range_weight' => CarrierState::BILLING_PRICE === $billing ? null : (int) $object->id,
                    'id_carrier' => (int) $carrier->id,
                    'id_zone' => (int) $idZone,
                    'price' => (float) $price,
                ];
            }
            if ([] !== $prices && !$carrier->addDeliveryPrice($prices, true)) {
                throw new \RuntimeException(sprintf('The costs of the range %s-%s of carrier %d could not be saved.', $range['from'], $range['to'], (int) $carrier->id));
            }
        }
    }

    /**
     * Sets a property of the carrier with the type its column holds: the PrestaShop 8 docblocks
     * declare max_weight as int and delay as string, but the ObjectModel stores a decimal and one
     * text per language.
     */
    private static function assign(\Carrier $carrier, string $property, mixed $value): void
    {
        $carrier->{$property} = $value;
    }
}
