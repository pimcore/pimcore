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

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\RetryableException;
use Exception;
use League\Flysystem\Filesystem;
use League\Flysystem\UnableToMoveFile;
use Pimcore;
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
            static function () use (&$failCommit): void {
                // not while the files are moved back, the transaction is gone then
                if ($failCommit && Db::get()->isTransactionActive()) {
                    Db::get()->setRollbackOnly();
                }
            },
            $renamesDirectories
        );
        [$folder, $files] = $this->createFolderWithFiles($storage);
        $oldPath = $folder->getRealFullPath();

        $failCommit = true;
        $folder->setFilename('renamed-' . $folder->getFilename());

        try {
            $folder->save();
            $this->fail('The commit did not fail');
        } catch (DbalException) {
            // expected
        }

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
                if (!$failMoves) {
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
