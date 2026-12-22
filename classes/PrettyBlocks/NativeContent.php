<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use PrestaShop\PrestaShop\Adapter\Presenter\Object\ObjectPresenter;

/**
 * The product, category or CMS page a description zone belongs to, as the Smarty variable its native block
 * reads. On the page of the entity the core assigns it; the preview page has to do it itself.
 */
class NativeContent
{
    /**
     * @return array<string, array<string, mixed>> variable name => presented entity; empty for an ordinary
     *                                              zone, or an entity that is not on this shop
     */
    public function variables(string $zone, int $idLang, int $idShop): array
    {
        $entity = DynamicZones::entity($zone);
        if (null === $entity) {
            return [];
        }
        $object = match ($entity['variable']) {
            'product' => new \Product($entity['id'], false, $idLang, $idShop),
            'category' => new \Category($entity['id'], $idLang, $idShop),
            'cms' => new \CMS($entity['id'], $idLang, $idShop),
        };
        if (!\Validate::isLoadedObject($object) || !$object->isAssociatedToShop($idShop)) {
            return [];
        }
        $presented = (new ObjectPresenter())->present($object);
        if ('product' === $entity['variable']) {
            $presented['id_product'] = $entity['id'];
        }

        return [$entity['variable'] => $presented];
    }
}
