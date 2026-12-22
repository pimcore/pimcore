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
use Pimcore\Helper\StopMessengerWorkersTrait;
use Pimcore\Model\Tool\SettingsStore;

/**
 * @internal
 */
final readonly class SettingsStoreGateway implements SettingsStoreGatewayInterface
{
    use StopMessengerWorkersTrait;

    public function has(string $id, string $scope): bool
    {
        return SettingsStore::get($id, $scope) !== null;
    }

    /**
     * @throws Exception
     */
    public function set(string $id, string $scope, string $data): void
    {
        SettingsStore::set($id, $data, SettingsStore::TYPE_STRING, $scope);

        // as after a save through the LocationAwareConfigRepository: workers that already read the
        // entry restart with the new values
        $this->stopMessengerWorkers();
    }
}
