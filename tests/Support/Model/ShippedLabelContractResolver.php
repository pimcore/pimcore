<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Tests\Support\Model;

use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\LabelResolverInterface;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;

/**
 * A third party's implementation of the label contract as it shipped, written against those three
 * methods and nothing else. It stands in for the code outside this repository that the interface
 * promises to keep working, so that adding a method to {@see LabelResolverInterface} stops being a
 * silent break and becomes a failing build here.
 *
 * It is deliberately not a mock: a mock satisfies whatever the interface happens to declare today,
 * which is the opposite of what has to be pinned.
 *
 * @internal
 */
final class ShippedLabelContractResolver implements LabelResolverInterface
{
    public function preload(LabelEntityType $entityType, array $entityIds, string $language): void
    {
    }

    public function getTitle(
        StoreConfig|CollectionConfig|GroupConfig|KeyConfig $entity,
        string $language
    ): ?string {
        return $this->getStoredTitle($entity, $language) ?? $entity->getName();
    }

    public function getStoredTitle(
        StoreConfig|CollectionConfig|GroupConfig|KeyConfig $entity,
        string $language
    ): ?string {
        return null;
    }
}
