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

namespace Pimcore\Tests\Support\Util\DefaultValueGenerator;

use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\DefaultValueGeneratorInterface;
use Pimcore\Model\DataObject\Concrete;

/**
 * Generates a value that names where it was generated, so a test sees both that the generator ran and the
 * context it got.
 */
final class ContextReportingDefaultValueGenerator implements DefaultValueGeneratorInterface
{
    public function getValue(Concrete $object, Data $fieldDefinition, array $context): mixed
    {
        return sprintf(
            'generated:%s:%s:%s',
            $context['containerType'] ?? '',
            $context['ownerName'] ?? '',
            $context['index'] ?? ''
        );
    }
}
