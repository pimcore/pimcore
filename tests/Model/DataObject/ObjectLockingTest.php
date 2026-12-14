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

namespace Pimcore\Tests\Model\DataObject;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use InvalidArgumentException;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * Class ObjectLockingTest
 *
 * @package Pimcore\Tests\Model\DataObject
 *
 * @group model.dataobject.object
 */
final class ObjectLockingTest extends ModelTestCase
{
    public function testGetByIdSupportsLockParam(): void
    {
        $object = TestHelper::createEmptyObject();

        foreach ([true, false] as $lock) {
            $loaded = Concrete::getById($object->getId(), ['force' => true, 'lock' => $lock]);
            $this->assertInstanceOf(Concrete::class, $loaded);
            $this->assertSame($object->getId(), $loaded->getId());
        }
    }

    public function testGetByPathSupportsLockParam(): void
    {
        $object = TestHelper::createEmptyObject();

        foreach ([true, false] as $lock) {
            $loaded = DataObject::getByPath($object->getFullPath(), ['force' => true, 'lock' => $lock]);
            $this->assertInstanceOf(Concrete::class, $loaded);
            $this->assertSame($object->getId(), $loaded->getId());
        }
    }

    public function testLockParamIsAcceptedForFolders(): void
    {
        $folder = DataObject::getById(1, ['lock' => true]);

        $this->assertInstanceOf(Folder::class, $folder);
    }

    public function testGetByIdRejectsNonBooleanLockParam(): void
    {
        $object = TestHelper::createEmptyObject();

        $this->expectException(InvalidArgumentException::class);
        Concrete::getById($object->getId(), ['force' => true, 'lock' => 'false']);
    }

    public function testGetByPathRejectsNonBooleanLockParam(): void
    {
        $object = TestHelper::createEmptyObject();

        $this->expectException(InvalidArgumentException::class);
        DataObject::getByPath($object->getFullPath(), ['lock' => 1]);
    }

    public function testGetByPathRejectsNonBooleanLockParamForMissingPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DataObject::getByPath('/some/path/that/does/not/exist', ['lock' => 'false']);
    }

    public function testGetByIdRejectsNullLockParam(): void
    {
        $object = TestHelper::createEmptyObject();

        $this->expectException(InvalidArgumentException::class);
        Concrete::getById($object->getId(), ['force' => true, 'lock' => null]);
    }

    public function testGetDataAppendsForUpdateOnlyWhenRequested(): void
    {
        $object = TestHelper::createEmptyObject();
        $dao = $object->getDao();
        $originalDb = $dao->db;

        $capturedSql = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturnCallback(
            function (string $sql, array $params = [], array $types = []) use (&$capturedSql): array|false {
                $capturedSql[] = $sql;

                return false;
            }
        );

        $dao->db = $connection;

        try {
            $dao->getData();
            $dao->getData(true);
        } finally {
            $dao->db = $originalDb;
        }

        $this->assertCount(2, $capturedSql);
        $this->assertStringNotContainsString('FOR UPDATE', $capturedSql[0], 'Hydration query must not lock by default.');
        $this->assertStringContainsString('FOR UPDATE', $capturedSql[1], 'Hydration query must lock when requested.');
    }

    public function testDefaultLoadDoesNotWaitForARowLock(): void
    {
        $object = TestHelper::createEmptyObject();
        $id = $object->getId();

        $blocker = $this->lockStoreRow($object);

        try {
            // hydration is a plain read and succeeds despite the concurrently held row lock
            $loaded = Concrete::getById($id, ['force' => true]);
            $this->assertInstanceOf(Concrete::class, $loaded);

            $loaded = Concrete::getById($id, ['force' => true, 'lock' => false]);
            $this->assertInstanceOf(Concrete::class, $loaded);
        } finally {
            $this->release($blocker);
        }
    }

    public function testLockParamWaitsForARowLockEndToEnd(): void
    {
        $object = TestHelper::createEmptyObject();
        $id = $object->getId();

        $blocker = $this->lockStoreRow($object);

        try {
            $lockWaitDetected = false;

            try {
                Concrete::getById($id, ['force' => true, 'lock' => true]);
            } catch (LockWaitTimeoutException) {
                $lockWaitDetected = true;
            }

            $this->assertTrue(
                $lockWaitDetected,
                'Loading with the lock option was expected to wait for the concurrently held row lock.'
            );
        } finally {
            $this->release($blocker);
        }
    }

    public function testLockParamReadsFromTheDatabaseInsteadOfTheCache(): void
    {
        $object = TestHelper::createEmptyObject();
        $id = $object->getId();

        // registered in the runtime cache: a cache hit would not take the row lock
        $this->assertInstanceOf(Concrete::class, Concrete::getById($id, ['force' => true]));
        $this->assertTrue(RuntimeCache::isRegistered('object_' . $id));

        $blocker = $this->lockStoreRow($object);

        try {
            $lockWaitDetected = false;

            try {
                Concrete::getById($id, ['lock' => true]);
            } catch (LockWaitTimeoutException) {
                $lockWaitDetected = true;
            }

            $this->assertTrue(
                $lockWaitDetected,
                'The lock option must not be served from the cache, it has to wait for the row lock.'
            );
        } finally {
            $this->release($blocker);
        }
    }

    public function testLockParamLocksTheObjectsRowLikeASave(): void
    {
        $object = TestHelper::createEmptyObject();
        $id = $object->getId();

        $db = Db::get();
        $other = DriverManager::getConnection($db->getParams());
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $db->beginTransaction();

        try {
            Concrete::getById($id, ['lock' => true]);

            // save() locks the objects row first, so a locking load has to hold it as well, otherwise a concurrent
            // save and a locking load wait for each other's row
            $timedOut = false;

            try {
                $other->fetchOne('SELECT id FROM objects WHERE id = ? FOR UPDATE', [$id]);
            } catch (LockWaitTimeoutException) {
                $timedOut = true;
            }

            $this->assertTrue($timedOut, 'The locking load has to hold the objects row until its transaction ends.');
        } finally {
            $db->rollBack();
            $other->close();
            RuntimeCache::clear();
        }
    }

    public function testFailedLockingLoadKeepsTheCachedObject(): void
    {
        $object = TestHelper::createEmptyObject();
        $id = $object->getId();
        $cached = Concrete::getById($id, ['force' => true]);

        $blocker = $this->lockStoreRow($object);

        try {
            try {
                Concrete::getById($id, ['lock' => true]);
                $this->fail('The locking load was expected to run into the held row lock.');
            } catch (LockWaitTimeoutException) {
                // expected
            }

            $this->assertSame($cached, RuntimeCache::get('object_' . $id));
        } finally {
            $this->release($blocker);
        }
    }

    public function testFailedLockingLoadDoesNotLeaveAHalfLoadedObjectBehind(): void
    {
        $object = TestHelper::createEmptyObject();
        $id = $object->getId();
        RuntimeCache::clear();

        $blocker = $this->lockStoreRow($object);

        try {
            try {
                Concrete::getById($id, ['lock' => true]);
                $this->fail('The locking load was expected to run into the held row lock.');
            } catch (LockWaitTimeoutException) {
                // expected
            }

            $registered = RuntimeCache::isRegistered('object_' . $id) ? RuntimeCache::get('object_' . $id) : null;
            $this->assertNull($registered, 'A half loaded object must not stay in the runtime cache.');
        } finally {
            $this->release($blocker);
        }
    }

    /**
     * Holds an exclusive lock on the data row of the object from a second connection and makes the lock wait of the
     * default connection fail fast.
     */
    private function lockStoreRow(Concrete $object): Connection
    {
        $db = Db::get();

        $blocker = DriverManager::getConnection($db->getParams());
        $blocker->beginTransaction();
        $blocker->executeQuery(
            'SELECT oo_id FROM object_store_' . $object->getClassId() . ' WHERE oo_id = ? FOR UPDATE',
            [$object->getId()]
        );

        $db->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        return $blocker;
    }

    private function release(Connection $blocker): void
    {
        Db::get()->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        $blocker->rollBack();
        $blocker->close();
        RuntimeCache::clear();
    }
}
