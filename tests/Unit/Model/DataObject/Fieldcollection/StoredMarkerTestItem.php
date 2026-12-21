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

namespace Pimcore\Tests\Unit\Model\DataObject\Fieldcollection;

use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;

/**
 * A field collection item without a definition, so its serialization can be tested without a booted system.
 */
final class StoredMarkerTestItem extends AbstractData
{
    protected string $type = 'storedMarkerTest';

    protected function getLazyLoadedFieldNames(): array
    {
        return [];
    }
}
