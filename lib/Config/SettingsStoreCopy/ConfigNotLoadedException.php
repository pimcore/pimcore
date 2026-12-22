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

namespace Pimcore\Config\SettingsStoreCopy;

use LogicException;

/**
 * Thrown by {@see ConfigProviderInterface::getValues()} when the values of a setting cannot be
 * copied, because the configuration of this process does not hold the configured values.
 * The message is shown to the user and should say how to go on.
 */
final class ConfigNotLoadedException extends LogicException
{
}
