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
 * The supported way to read the label one option of a select or multiselect key is shown under,
 * for the packages that render one. The implementation behind it stays internal.
 *
 * The chain is the one {@see LabelResolverInterface} walks for a title - the requested language,
 * the languages it falls back to transitively, the installation default language - and then it
 * ends, at null. There is no stored rung below it: the authored label lives in the key's
 * definition, so it is a render-time fallback the caller already holds, the way an entity's
 * technical name is for a title.
 *
 * An option is addressed by (key id, option value). The group is deliberately not part of that
 * address: a group's `definitionOverride` narrows the option list by VALUE and the labels that
 * survive are the key's own pairs ({@see KeyGroupRelation::applyOptionSubset()}), so two groups
 * cannot disagree on the label of one value.
 */
interface OptionLabelResolverInterface
{
    /**
     * Reads the option labels of a set of keys with a single statement, so that resolving them
     * afterwards costs nothing.
     *
     * @param int[] $keyIds
     */
    public function preload(array $keyIds, string $language): void;

    /**
     * The stored label of the option, or null - never the authored one.
     */
    public function getLabel(int $keyId, string $optionValue, string $language): ?string;

    /**
     * The stored label together with whether a label row supplied it, for a caller that has to
     * tell a localized label from the authored one it would otherwise render.
     */
    public function resolveLabel(int $keyId, string $optionValue, string $language): ResolvedLabel;
}
