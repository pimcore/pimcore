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

namespace Pimcore\Tests\Model\DataType\ClassificationStore;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;

/**
 * MariaDB >= 11.6.2 enables innodb_snapshot_isolation by default, MySQL does not have the variable at all.
 *
 * Where it is on, a locking read or a write of a row that another transaction committed after the snapshot of the
 * current transaction is rejected (error 1020, a retryable DeadlockException) instead of being answered from the
 * current state of the row. A test which interleaves two connections that way has to expect the rejection there.
 *
 * @internal
 */
trait SnapshotIsolationTrait
{
    private function isSnapshotIsolationEnforced(Connection $connection): bool
    {
        $variable = $connection->fetchAssociative("SHOW VARIABLES LIKE 'innodb\_snapshot\_isolation'");

        return $variable !== false && in_array(strtolower((string) $variable['Value']), ['on', '1'], true);
    }

    /**
     * @param callable(): mixed $operation
     */
    private function assertRejectedBySnapshotIsolation(callable $operation): void
    {
        try {
            $operation();
        } catch (DeadlockException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The operation was expected to be rejected by innodb_snapshot_isolation.');
    }
}
