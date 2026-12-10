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
 * The label lookups that also say where the value came from, for the packages that have to decide
 * something about the string rather than only render it.
 *
 * {@see LabelResolverInterface} answers what to show. These two answer that plus which rung of the
 * chain produced it, as a {@see ResolvedLabel}: a caller that must know whether a string is already
 * the text somebody wrote for the requested language cannot get that from a non-null return, because
 * the last stored rung of the title chain is the entity's own column, which holds the technical name.
 *
 * This extends {@see LabelResolverInterface} rather than standing beside it, so a consumer that needs
 * the provenance injects one contract and still has {@see LabelResolverInterface::preload()} and the
 * plain lookups on it. A consumer that only renders a title keeps the narrower contract, which is the
 * one third parties implement.
 *
 * One {@see LabelResolverInterface::preload()} warms a set of entities for both fields at once - a
 * label row carries the title and the description together - so a page of keys costs one statement
 * whichever of these is read afterwards.
 */
interface ResolvedLabelProviderInterface extends LabelResolverInterface
{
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
