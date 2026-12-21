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

use Exception;

/**
 * The settings store entries `pimcore:config:copy-to-settings-store` checks and writes.
 *
 * @internal
 */
interface SettingsStoreGatewayInterface
{
    public function has(string $id, string $scope): bool;

    /**
     * Writes the entry as a string, as {@see \Pimcore\Config\LocationAwareConfigRepository::saveConfig()} does.
     *
     * @throws Exception
     */
    public function set(string $id, string $scope, string $data): void;
}
