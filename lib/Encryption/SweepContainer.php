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

namespace Pimcore\Encryption;

/**
 * Where ciphertext lives. The first six are columns of the data tables, the last two are serialized
 * payloads, counted in payloads.
 *
 * @internal
 */
enum SweepContainer: string
{
    case Object = 'object';
    case LocalizedField = 'localizedfield';
    case FieldCollection = 'fieldcollection';
    case ObjectBrick = 'objectbrick';
    case Block = 'block';
    case ClassificationStore = 'classificationstore';
    case Version = 'version';
    case RecycleBin = 'recyclebin';
}
