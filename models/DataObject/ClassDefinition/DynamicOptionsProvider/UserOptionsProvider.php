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

namespace Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider;

use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\User;
use Pimcore\Model\DataObject\Concrete;
use WeakMap;

class UserOptionsProvider implements SelectOptionsProviderInterface
{
    /**
     * The full list, per definition it has already been resolved for.
     *
     * @var WeakMap<User, array<int, array{value: int, key: string}>>
     */
    private WeakMap $fullOptions;

    public function __construct()
    {
        $this->fullOptions = new WeakMap();
    }

    public function getOptions(array $context, Data $fieldDefinition): array
    {
        if (!$fieldDefinition instanceof User) {
            return [];
        }

        // only the layout is narrowed, the lookup, the grid config and the field definition get every user
        if (($context['purpose'] ?? null) === 'layout') {
            $heldValues = $fieldDefinition->getOptionsForHeldValues($context);
            if ($heldValues !== null) {
                return $heldValues;
            }

            // the context does not address the holder (a field collection item, a classification
            // store key): narrowing it would answer with a user that field does not hold, and an
            // empty list leaves the stored id in the editor with no label. So the layout keeps any
            // list it already carries, and resolves the full one below where there is none - which
            // is the usual case since the option list stopped being embedded in the serialized
            // definition and started being built at the enrichment boundary.
            $carried = $fieldDefinition->getOptions();
            if (!empty($carried)) {
                return $carried;
            }
        }

        return $this->getFullOptions($fieldDefinition);
    }

    /**
     * The option per backend user, resolved once per definition and reused after that.
     *
     * Reused because enrichment is not a once-per-request event: FieldDefinitionEnrichmentModelTrait
     * enriches on every unsuppressed field definition lookup, a localized getter reaches that path
     * through Localizedfield::getLocalizedValue() on every read, and the layout narrowing itself
     * reaches it once per language when it reads the values the holder holds. Resolving per call is
     * one user listing per read; this is one per definition, which is what the definition's own load
     * cost before this field had a provider.
     *
     * It is held HERE and not read back off the definition's options, which carry the full list
     * only until a narrowed layout overwrites them - handing that narrowed list to the next field
     * definition enrichment would name the users one object holds as every backend user. The map is
     * keyed weakly, so an entry lives exactly as long as the definition it was resolved for: the
     * runtime cache dropping a class definition drops this with it.
     *
     * @return array<int, array{value: int, key: string}>
     */
    private function getFullOptions(User $fieldDefinition): array
    {
        if (!isset($this->fullOptions[$fieldDefinition])) {
            // configureOptions() writes to the (cached) definition, so put back what it held
            $previous = $fieldDefinition->getOptions();
            $fieldDefinition->configureOptions();

            // the definition's accessor types its answer only as array, so the shape
            // configureOptions() has just written is named here, where it enters the map
            /** @var array<int, array{value: int, key: string}> $resolved */
            $resolved = $fieldDefinition->getOptions() ?? [];

            $this->fullOptions[$fieldDefinition] = $resolved;
            $fieldDefinition->setOptions($previous);
        }

        return $this->fullOptions[$fieldDefinition];
    }

    /**
     * Whether the list this returns is the same whatever object is in front of it.
     *
     * It is, everywhere but a layout this narrows to the users one object holds. Reporting it is
     * what keeps a user field that is NOT narrowed - a classification store key, a field collection
     * field - on the behaviour it had before it got a provider: {@see SelectionProviderTrait} leaves
     * `dynamicOptions` false on it, so an option subset assigned to a key is still applied to it,
     * and a consumer that only reads a static list (the Studio key configuration) still gets one.
     */
    public function hasStaticOptions(array $context, Data $fieldDefinition): bool
    {
        if (!$fieldDefinition instanceof User) {
            return false;
        }

        if (($context['purpose'] ?? null) !== 'layout') {
            return true;
        }

        // a layout lookup without an object narrows nothing, but it is also not this provider's
        // answer for one: the full list is left to the callers that ask for it with a purpose of
        // their own, rather than resolved on a definition build that has no editor in front of it
        return ($context['object'] ?? null) instanceof Concrete
            && !$fieldDefinition->narrowsLayoutOptions($context);
    }

    public function getDefaultValue(array $context, Data $fieldDefinition): ?string
    {
        if ($fieldDefinition instanceof User) {
            return $fieldDefinition->getDefaultValue();
        }

        return null;
    }
}
