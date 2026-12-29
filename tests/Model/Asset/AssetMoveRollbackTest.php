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

namespace Pimcore\Tests\Model\Asset;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\RetryableException;
use Exception;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToMoveFile;
use Pimcore;
use Pimcore\Asset\StorageQueue\QueueAwareStorageAdapter;
use Pimcore\Asset\StorageQueue\StorageOperationQueueRepository;
use Pimcore\Config;
use Pimcore\Db;
use Pimcore\Event\AssetEvents;
use Pimcore\Event\VersionEvents;
use Pimcore\Model\Asset;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\AssetStorageTestTrait;
use Pimcore\Tests\Support\Util\TestHelper;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * The files of an asset are moved before the transaction of the save is committed, so they have to be moved back when
 * the save fails afterwards.
 *
 * @see https://github.com/pimcore/pimcore/issues/18238
 *
 * @group model.asset.asset
 */
class AssetMoveRollbackTest extends ModelTestCase
{
    use AssetStorageTestTrait;

    private array $registeredListeners = [];

    /** @var list<string> */
    private array $moves = [];

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            Pimcore::getEventDispatcher()->removeListener($eventName, $listener);
        }
        $this->registeredListeners = [];
        $this->restoreAssetStorage();

        parent::tearDown();
    }

    /**
     * @dataProvider failureProvider
     */
    public function testFileIsMovedBackWhenTheVersionCannotBeSaved(Throwable $failure): void
    {
        $storage = $this->replaceAssetStorage($this->recordMove(...));
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $content = $storage->read($oldPath);

        $this->addListener(VersionEvents::PRE_SAVE, static fn () => throw $failure);

        $fileWasBackForFailureListeners = false;
        $this->addListener(
            AssetEvents::POST_UPDATE_FAILURE,
            static function () use ($storage, $oldPath, &$fileWasBackForFailureListeners): void {
                // dispatched by saveVersion() first and by save() last
                $fileWasBackForFailureListeners = $storage->fileExists($oldPath);
            }
        );

        $asset->setFilename('renamed-' . $asset->getFilename());
        $this->assertSaveFails($asset, $failure);

        $this->assertSame($oldPath, $this->getPersistedPath($asset));
        $this->assertSame($content, $storage->read($oldPath));
        $this->assertFalse($storage->fileExists($asset->getRealFullPath()));
        if ($failure instanceof Exception) {
            $this->assertTrue($fileWasBackForFailureListeners);
        }
    }

    public static function failureProvider(): array
    {
        return [
            'exception' => [new RuntimeException('no space left on device')],
            'error' => [new TypeError('broken listener')],
        ];
    }

    /**
     * @dataProvider storageProvider
     */
    public function testFolderIsMovedBackWhenTheCommitFails(bool $renamesDirectories): void
    {
        $failCommit = false;
        $storage = $this->replaceAssetStorage(
            static function (string $source) use (&$failCommit): void {
                // not while the files are moved back, that is done in another transaction
                if ($failCommit && !str_starts_with($source, 'renamed-')) {
                    Db::get()->setRollbackOnly();
                }
            },
            $renamesDirectories
        );
        [$folder, $files] = $this->createFolderWithFiles($storage);
        $oldPath = $folder->getRealFullPath();

        $failCommit = true;
        $folder->setFilename('renamed-' . $folder->getFilename());

        $this->assertCommitFails($folder);

        $this->assertSame($oldPath, $this->getPersistedPath($folder));
        $this->assertSame($files, $this->readFiles($storage, $oldPath));
        $this->assertSame([], $this->readFiles($storage, $folder->getRealFullPath()));
    }

    public static function storageProvider(): array
    {
        return [
            'directories are renamed' => [true],
            'files are moved one by one' => [false],
        ];
    }

    public function testFileIsNotMovedBackWhenTheSaveFailsAfterTheCommit(): void
    {
        $storage = $this->replaceAssetStorage($this->recordMove(...));
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $content = $storage->read($oldPath);

        $failure = new RuntimeException('broken listener');
        $this->addListener(AssetEvents::POST_UPDATE, static fn () => throw $failure);

        $asset->setFilename('renamed-' . $asset->getFilename());
        $this->assertSaveFails($asset, $failure);

        $this->assertSame($asset->getRealFullPath(), $this->getPersistedPath($asset), 'the rename was committed');
        $this->assertSame($content, $storage->read($asset->getRealFullPath()));
        $this->assertFalse($storage->fileExists($oldPath));
    }

    /**
     * The repeated save reads new data from the new path, so nothing may be moved back in between.
     */
    public function testNewDataSurvivesARetriedRename(): void
    {
        $storage = $this->replaceAssetStorage($this->recordMove(...));
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $newContent = file_get_contents(TestHelper::resolveFilePath('assets/images/image4.jpg'));

        $this->failVersionsWithDeadlocks(1);
        $asset->setData($newContent);
        $asset->setFilename('renamed-' . $asset->getFilename());
        $asset->save();

        $this->assertSame($asset->getRealFullPath(), $this->getPersistedPath($asset));
        $this->assertSame($newContent, $storage->read($asset->getRealFullPath()));
        $this->assertFalse($storage->fileExists($oldPath));
    }

    public function testFileIsMovedBackOnceWhenAllRetriesFail(): void
    {
        $storage = $this->replaceAssetStorage($this->recordMove(...));
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $content = $storage->read($oldPath);

        $this->failVersionsWithDeadlocks(PHP_INT_MAX);
        $asset->setFilename('renamed-' . $asset->getFilename());
        $this->moves = [];

        try {
            $asset->save();
            $this->fail('The save did not fail');
        } catch (RetryableException) {
            // expected
        }

        $this->assertSame($oldPath, $this->getPersistedPath($asset));
        $this->assertSame($content, $storage->read($oldPath));

        $moveBack = ltrim($asset->getRealFullPath(), '/') . ' > ' . ltrim($oldPath, '/');
        $this->assertCount(1, array_keys($this->moves, $moveBack, true));
    }

    public function testAllOtherFilesAreMovedBackWhenOneOfThemCannotBe(): void
    {
        $failMoves = false;
        $movedFiles = [];
        $strandedFile = null;
        $failure = UnableToMoveFile::fromLocationTo('source', 'destination');
        $storage = $this->replaceAssetStorage(
            static function (string $source, string $destination) use (&$failMoves, &$movedFiles, &$strandedFile, $failure): void {
                if (!$failMoves || pathinfo($source, PATHINFO_EXTENSION) === '') {
                    // the attempt to move the folder in one step
                    return;
                }
                if (str_starts_with($source, 'renamed-')) {
                    // the first file which is moved back
                    $strandedFile ??= basename($source);
                    if ($strandedFile === basename($source)) {
                        throw UnableToMoveFile::fromLocationTo($source, $destination);
                    }
                } elseif (count($movedFiles) === 3) {
                    throw $failure;
                } else {
                    $movedFiles[] = basename($source);
                }
            },
            false
        );
        [$folder, $files] = $this->createFolderWithFiles($storage);
        $oldPath = $folder->getRealFullPath();

        $failMoves = true;
        $folder->setFilename('renamed-' . $folder->getFilename());
        $this->assertSaveFails($folder, $failure);

        $this->assertCount(3, $movedFiles);
        $this->assertSame($oldPath, $this->getPersistedPath($folder));
        $this->assertSame(array_diff_key($files, [$strandedFile => true]), $this->readFiles($storage, $oldPath));
    }

    /**
     * The files were moved completely here, so they are not covered by the rollback of a partial move.
     */
    public function testOtherFilesOfAFolderAreMovedBackAfterAFailedCommitWhenOneOfThemCannotBe(): void
    {
        $failCommit = false;
        $storage = $this->replaceAssetStorage(
            static function (string $source, string $destination) use (&$failCommit): void {
                if ($failCommit && !str_starts_with($source, 'renamed-')) {
                    Db::get()->setRollbackOnly();
                }
                if (str_starts_with($source, 'renamed-') && basename($source) === 'image2.jpg') {
                    throw UnableToMoveFile::fromLocationTo($source, $destination);
                }
            },
            false
        );
        [$folder, $files] = $this->createFolderWithFiles($storage);
        $oldPath = $folder->getRealFullPath();

        $failCommit = true;
        $folder->setFilename('renamed-' . $folder->getFilename());
        $this->assertCommitFails($folder);

        $this->assertSame($oldPath, $this->getPersistedPath($folder));
        $this->assertSame(array_diff_key($files, ['image2.jpg' => true]), $this->readFiles($storage, $oldPath));
        $this->assertSame(
            ['image2.jpg' => $files['image2.jpg']],
            $this->readFiles($storage, $folder->getRealFullPath()),
            'the file that cannot be moved back is kept'
        );
    }

    /**
     * @dataProvider persistedPathProvider
     */
    public function testFileIsNotMovedBackWhenTheOldPathIsNotConfirmed(Throwable|string|null $persistedPath): void
    {
        $storage = $this->replaceAssetStorage($this->recordMove(...));
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $content = $storage->read($oldPath);

        $dao = new class($persistedPath) extends Asset\Dao {
            public function __construct(private readonly Throwable|string|null $persistedPath)
            {
            }

            public function getCurrentFullPathForUpdate(): ?string
            {
                return $this->persistedPath instanceof Throwable ? throw $this->persistedPath : $this->persistedPath;
            }
        };
        $dao->setModel($asset);
        $dao->configure();
        $asset->setDao($dao);

        $failure = new RuntimeException('no space left on device');
        $this->addListener(VersionEvents::PRE_SAVE, static fn () => throw $failure);
        $asset->setFilename('renamed-' . $asset->getFilename());
        $this->assertSaveFails($asset, $failure);

        $this->assertSame($content, $storage->read($asset->getRealFullPath()));
        $this->assertFalse($storage->fileExists($oldPath));
    }

    public static function persistedPathProvider(): array
    {
        return [
            'database cannot be reached' => [new RuntimeException('server has gone away')],
            'moved by another process' => ['/moved/by/another/process.jpg'],
            'deleted by another process' => [null],
        ];
    }

    public function testAssetIsLockedWhileItsFileIsMovedBack(): void
    {
        $otherConnection = DriverManager::getConnection(Db::get()->getParams());
        $assetId = null;
        $lockedByMoveBack = null;
        $this->replaceAssetStorage(
            static function (string $source) use ($otherConnection, &$assetId, &$lockedByMoveBack): void {
                if (!str_starts_with($source, 'renamed-')) {
                    return;
                }

                try {
                    $otherConnection->fetchOne('SELECT id FROM assets WHERE id = ? FOR UPDATE NOWAIT', [$assetId]);
                    $lockedByMoveBack = false;
                } catch (DbalException) {
                    $lockedByMoveBack = true;
                }
            }
        );
        $asset = TestHelper::createImageAsset();
        $assetId = $asset->getId();

        $failure = new RuntimeException('no space left on device');
        $this->addListener(VersionEvents::PRE_SAVE, static fn () => throw $failure);
        $asset->setFilename('renamed-' . $asset->getFilename());

        try {
            $this->assertSaveFails($asset, $failure);

            $this->assertTrue($lockedByMoveBack);
            $this->assertFalse(Db::get()->isTransactionActive());
            $this->assertSame(
                $assetId,
                (int) $otherConnection->fetchOne('SELECT id FROM assets WHERE id = ? FOR UPDATE NOWAIT', [$assetId]),
                'the lock is released afterwards'
            );
        } finally {
            $otherConnection->close();
        }
    }

    public function testFileIsMovedBackWhenTheStorageFailsAfterTheMove(): void
    {
        $adapter = new class($this->createAssetStorageRoot()) extends LocalFilesystemAdapter {
            public ?Throwable $failure = null;

            public function directoryExists(string $location): bool
            {
                return $this->failure !== null ? throw $this->failure : parent::directoryExists($location);
            }
        };
        $storage = $this->useAssetStorageAdapter($adapter);
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $content = $storage->read($oldPath);

        $adapter->failure = UnableToCheckDirectoryExistence::forLocation($oldPath);
        $asset->setFilename('renamed-' . $asset->getFilename());
        $this->assertSaveFails($asset, $adapter->failure);

        $this->assertSame($oldPath, $this->getPersistedPath($asset));
        $this->assertSame($content, $storage->read($oldPath));
        $this->assertFalse($storage->fileExists($asset->getRealFullPath()));
    }

    public function testQueuedFolderMoveIsRolledBackWithTheDatabase(): void
    {
        $db = Db::get();
        // not part of install.sql, see doc/02_Assets/05_Asset_Storage_Operation_Queue.md
        $db->executeStatement(
            'CREATE TABLE IF NOT EXISTS `asset_storage_operation_queue` (
                `id` INT UNSIGNED AUTO_INCREMENT NOT NULL,
                `storage` VARCHAR(50) NOT NULL,
                `operation` ENUM(\'move\',\'delete\') NOT NULL,
                `source_prefix` VARCHAR(765) NOT NULL,
                `target_prefix` VARCHAR(765) DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `copy_options` JSON DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;'
        );
        $db->executeStatement('DELETE FROM asset_storage_operation_queue');
        $repository = new StorageOperationQueueRepository($db);

        $failCommit = false;
        $storage = $this->useAssetStorageAdapter(new QueueAwareStorageAdapter(
            $this->createAssetStorageAdapter(
                static function (string $source) use (&$failCommit): void {
                    if ($failCommit && !str_starts_with($source, 'renamed-')) {
                        Db::get()->setRollbackOnly();
                    }
                },
                false
            ),
            $repository,
            'asset'
        ));
        [$folder, $files] = $this->createFolderWithFiles($storage);
        $oldPath = $folder->getRealFullPath();

        $assetsConfig = Config::getSystemConfiguration('assets');
        $queueConfig = $assetsConfig;
        $queueConfig['storage_operation_queue']['enabled'] = true;
        Config::setSystemConfiguration($queueConfig, 'assets');

        try {
            $failCommit = true;
            $folder->setFilename('renamed-' . $folder->getFilename());
            $this->assertCommitFails($folder);

            $this->assertSame($oldPath, $this->getPersistedPath($folder));
            $this->assertFalse($repository->hasOperations('asset'));
            $this->assertSame($files, $this->readFiles($storage, $oldPath));
            $this->assertSame([], $this->readFiles($storage, $folder->getRealFullPath()));

            // the same move without a failing commit is queued, so the queue really was involved before
            $failCommit = false;
            $folder->save();

            $this->assertTrue($repository->hasOperations('asset'));
            $this->assertSame($files, $this->readFiles($storage, $folder->getRealFullPath()));
        } finally {
            Config::setSystemConfiguration($assetsConfig, 'assets');
            $db->executeStatement('DELETE FROM asset_storage_operation_queue');
        }
    }

    private function recordMove(string $source, string $destination): void
    {
        $this->moves[] = $source . ' > ' . $destination;
    }

    private function failVersionsWithDeadlocks(int $times): void
    {
        $this->addListener(VersionEvents::PRE_SAVE, static function () use (&$times): void {
            if ($times-- > 0) {
                throw new class('deadlock') extends Exception implements RetryableException {
                };
            }
        });
    }

    private function assertCommitFails(Asset $asset): void
    {
        try {
            $asset->save();
        } catch (DbalException) {
            return;
        }

        $this->fail('The commit did not fail');
    }

    private function assertSaveFails(Asset $asset, Throwable $expected): void
    {
        try {
            $asset->save();
        } catch (Throwable $e) {
            $this->assertSame($expected, $e);

            return;
        }

        $this->fail('The save did not fail');
    }

    private function getPersistedPath(Asset $asset): string
    {
        return Asset::getById($asset->getId(), ['force' => true])->getRealFullPath();
    }

    /**
     * @return array{Asset\Folder, array<string, string>}
     */
    private function createFolderWithFiles(Filesystem $storage): array
    {
        $folder = TestHelper::createAssetFolder();
        for ($i = 1; $i <= 4; $i++) {
            $asset = TestHelper::createImageAsset('', null, false, 'assets/images/image' . $i . '.jpg');
            $asset->setParentId($folder->getId());
            $asset->setFilename('image' . $i . '.jpg');
            $asset->save();
        }

        $files = $this->readFiles($storage, $folder->getRealFullPath());
        $this->assertCount(4, $files);

        return [$folder, $files];
    }

    /**
     * @return array<string, string> checksums by filename
     */
    private function readFiles(Filesystem $storage, string $directory): array
    {
        $files = [];
        foreach ($storage->listContents($directory, true) as $item) {
            if ($item->isFile()) {
                $files[basename($item->path())] = md5($storage->read($item->path()));
            }
        }
        ksort($files);

        return $files;
    }

    private function addListener(string $eventName, callable $listener): void
    {
        Pimcore::getEventDispatcher()->addListener($eventName, $listener);
        $this->registeredListeners[] = [$eventName, $listener];
    }
}
