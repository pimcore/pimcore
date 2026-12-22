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

            // the held value could not be read from this context: fall through to the full list,
            // which is what the layout carried before, rather than hand the editor an empty one
            // that would leave a held user rendered as its id
        }

        // configureOptions() writes to the (cached) definition, so put back what it held
        $previous = $fieldDefinition->getOptions();
        $fieldDefinition->configureOptions();
        $options = $fieldDefinition->getOptions() ?? [];
        $fieldDefinition->setOptions($previous);

        return $options;
    }

    public function hasStaticOptions(array $context, Data $fieldDefinition): bool
    {
        return false;
    }

    public function getDefaultValue(array $context, Data $fieldDefinition): ?string
    {
        if ($fieldDefinition instanceof User) {
            return $fieldDefinition->getDefaultValue();
        }

        return null;
    }
}
