<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\ToolException;

/**
 * Writes attribute groups and their values through AttributeGroup and ProductAttribute,
 * as Catalog > Attributes & Features > Attributes does.
 */
class AttributeService extends StructureWriter
{
    private const GROUP_ARGUMENTS = ['name' => 'name', 'public_name' => 'public_name', 'group_type' => 'group_type'];
    private const VALUE_ARGUMENTS = ['name' => 'name', 'color' => 'color'];

    public function __construct(
        \Db $db,
        private readonly AttributeRepository $attributes,
        private readonly RemoteImage $images,
    ) {
        parent::__construct($db);
    }

    /**
     * @param array<int, string> $names
     * @param array<int, string> $publicNames
     * @param list<int> $shops
     */
    public function createGroup(array $names, array $publicNames, string $type, array $shops): int
    {
        $group = new \AttributeGroup();
        self::setLang($group, 'name', $names);
        self::setLang($group, 'public_name', $publicNames);
        $group->group_type = $type;
        $group->id_shop_list = $shops;
        $this->save($group, self::GROUP_ARGUMENTS, 'attribute group');

        return (int) $group->id;
    }

    /**
     * @param array<int, string>|null $names
     * @param array<int, string>|null $publicNames
     */
    public function updateGroup(int $idGroup, int $idShop, ?array $names, ?array $publicNames, ?string $type): void
    {
        $group = new \AttributeGroup($idGroup);
        self::setLang($group, 'name', $names);
        self::setLang($group, 'public_name', $publicNames);
        if (null !== $type) {
            $group->group_type = $type;
        }
        $group->id_shop_list = [$idShop];
        $this->save($group, self::GROUP_ARGUMENTS, 'attribute group');
    }

    public function moveGroup(int $idGroup, int $idShop, int $position): void
    {
        $this->writePosition('attribute_group', 'id_attribute_group', '', $this->attributes->groupOrder($idShop), $idGroup, $position);
        self::notifyUpdate(new \AttributeGroup($idGroup));
    }

    /**
     * Deletes the group everywhere, with its values and what the core removes with them.
     *
     * @param list<int> $shops every shop of the group
     */
    public function deleteGroup(int $idGroup, int $idShop, array $shops): void
    {
        $valueIds = $this->attributes->valueIds($idGroup);
        $group = new \AttributeGroup($idGroup);
        $group->id_shop_list = $shops;
        if (!AllShopsContext::run($idShop, static fn (): bool => (bool) $group->delete())) {
            throw new \RuntimeException(sprintf('The attribute group %d could not be deleted.', $idGroup));
        }
        // The core leaves the texture images of the values behind. The group is gone already:
        // a file that cannot be removed only stays unused (unlink() reports it in the PHP log).
        foreach ($valueIds as $idAttribute) {
            if (is_file(_PS_COL_IMG_DIR_ . $idAttribute . '.jpg')) {
                unlink(_PS_COL_IMG_DIR_ . $idAttribute . '.jpg');
            }
        }
    }

    /**
     * @param array<int, string> $names
     * @param list<int> $shops
     */
    public function createValue(int $idGroup, array $names, ?string $color, array $shops): int
    {
        $value = new \ProductAttribute();
        $value->id_attribute_group = $idGroup;
        self::setLang($value, 'name', $names);
        $value->color = $color ?? '';
        $value->id_shop_list = $shops;
        $this->save($value, self::VALUE_ARGUMENTS, 'attribute value');

        return (int) $value->id;
    }

    /**
     * @param array<int, string>|null $names
     */
    public function updateValue(int $idAttribute, int $idShop, ?array $names, ?string $color): void
    {
        $value = new \ProductAttribute($idAttribute);
        self::setLang($value, 'name', $names);
        if (null !== $color) {
            $value->color = $color;
        }
        $value->id_shop_list = [$idShop];
        $this->save($value, self::VALUE_ARGUMENTS, 'attribute value');
    }

    public function moveValue(int $idAttribute, int $idGroup, int $idShop, int $position): void
    {
        $this->writePosition('attribute', 'id_attribute', '', $this->attributes->valueOrder($idGroup, $idShop), $idAttribute, $position);
        self::notifyUpdate(new \ProductAttribute($idAttribute));
    }

    /**
     * Deletes the value everywhere, with the combinations that hold it (as the core does).
     *
     * @param list<int> $shops every shop of the value
     */
    public function deleteValue(int $idAttribute, int $idShop, array $shops): void
    {
        $value = new \ProductAttribute($idAttribute);
        $value->id_shop_list = $shops;
        if (!AllShopsContext::run($idShop, static fn (): bool => (bool) $value->delete())) {
            throw new \RuntimeException(sprintf('The attribute value %d could not be deleted.', $idAttribute));
        }
        $this->deleteTexture($idAttribute);
    }

    public function setTexture(int $idAttribute, string $url, int $idShop): void
    {
        $this->images->store($url, $idShop, _PS_COL_IMG_DIR_, $idAttribute, null);
    }

    public function deleteTexture(int $idAttribute): void
    {
        $file = _PS_COL_IMG_DIR_ . $idAttribute . '.jpg';
        if (is_file($file) && !unlink($file)) {
            throw new ToolException('The texture image could not be removed.', 'Remove it from the value page in the back office.');
        }
    }

    public function textureUrl(int $idAttribute): ?string
    {
        if (!is_file(_PS_COL_IMG_DIR_ . $idAttribute . '.jpg')) {
            return null;
        }

        return (string) \Context::getContext()->link->getMediaLink(_THEME_COL_DIR_ . $idAttribute . '.jpg');
    }
}
