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

namespace Pimcore\Model\DataObject\Classificationstore;

/**
 * The supported way to read the title and the description a classification store entity is shown
 * under, for the packages that render one. The implementation behind it stays internal; this is the
 * contract.
 *
 * Every lookup walks the same chain - the requested language, the languages it falls back to
 * transitively, the installation's default language, and then the entity's own column, which for a
 * title only a key carries. They differ only in what happens when that chain produces nothing:
 * {@see self::getTitle()} falls through to the entity's technical name, so an editor never renders
 * an empty slot, while every other lookup ends at null, so a payload that must stay empty when
 * nothing is stored does not publish that name.
 *
 * {@see self::resolveTitle()} and {@see self::resolveDescription()} answer the same thing as
 * {@see self::getStoredTitle()} and {@see self::getDescription()} and say where it came from; see
 * {@see ResolvedLabel} for why that is not the same question as "did the chain answer".
 *
 * One {@see self::preload()} warms a set of entities for both fields at once - a label row carries
 * the title and the description together - so a page of keys costs one statement whichever of
 * these is read afterwards.
 */
interface LabelResolverInterface
{
    /**
     * Reads the labels of a set of entities of one type with a single statement, so that resolving
     * them afterwards costs nothing.
     *
     * @param int[] $entityIds
     */
    public function preload(LabelEntityType $entityType, array $entityIds, string $language): void;

    /**
     * The title to show, which is the entity's name when nothing else answers.
     */
    public function getTitle(
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
        string $language
    ): ?string;

    /**
     * The title that is actually stored for the entity, or null - never its name.
     */
    public function getStoredTitle(
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
        string $language
    ): ?string;

    /**
     * The description that is actually stored for the entity, or null. A description has no name to
     * fall through to, so this is the only description lookup there is.
     */
    public function getDescription(
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
        string $language
    ): ?string;

    /**
     * The stored title together with the rung it came from.
     */
    public function resolveTitle(
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
        string $language
    ): ResolvedLabel;

    /**
     * The stored description together with the rung it came from.
     */
    public function resolveDescription(
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
        string $language
    ): ResolvedLabel;
}
