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
 * The kind of classification store entity a {@see Label} row addresses. Every case has an entity
 * and {@see LabelResolver} resolves against all of them.
 */
enum LabelEntityType: string
{
    case Store = 'store';
    case Collection = 'collection';
    case Group = 'group';
    case SubGroup = 'subgroup';
    case Key = 'key';
}
