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

class UserOptionsProvider implements SelectOptionsProviderInterface
{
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
            // empty list leaves the stored id in the editor with no label. So the layout keeps the
            // list it already carries - which is the full one, put there by init() on the load -
            // and only resolves it again where there is none.
            $carried = $fieldDefinition->getOptions();
            if (!empty($carried)) {
                return $carried;
            }
        }

        // configureOptions() writes to the (cached) definition, so put back what it held
        $previous = $fieldDefinition->getOptions();
        $fieldDefinition->configureOptions();
        $options = $fieldDefinition->getOptions() ?? [];
        $fieldDefinition->setOptions($previous);

        return $options;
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
