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

use League\Flysystem\UnableToMoveFile;
use Pimcore\Model\Asset;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\AssetStorageTestTrait;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * @see https://github.com/pimcore/pimcore/issues/18238
 *
 * @group model.asset.asset
 */
class AssetMoveFailureTest extends ModelTestCase
{
    use AssetStorageTestTrait;

    private bool $failMoves = false;

    protected function tearDown(): void
    {
        $this->restoreAssetStorage();

        parent::tearDown();
    }

    public function testFailedMoveOfASingleFileCancelsTheRename(): void
    {
        $storage = $this->replaceAssetStorage($this->failWhenRequested(...));
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $content = $storage->read($oldPath);

        $this->failMoves = true;
        $asset->setFilename('renamed-' . $asset->getFilename());

        try {
            $asset->save();
            $this->fail('The failed move was not reported');
        } catch (UnableToMoveFile) {
            // expected
        }

        $this->assertSame(
            $oldPath,
            Asset::getById($asset->getId())->getRealFullPath(),
            'the instance with the rejected path is not in the runtime cache anymore'
        );
        $this->assertSame(
            $oldPath,
            Asset::getById($asset->getId(), ['force' => true])->getRealFullPath(),
            'the asset keeps the path at which its file still is'
        );
        $this->assertSame($content, $storage->read($oldPath));
        $this->assertFalse($storage->fileExists($asset->getRealFullPath()));
    }

    public function testAssetWithoutFileCanStillBeRenamed(): void
    {
        $storage = $this->replaceAssetStorage($this->failWhenRequested(...));
        $asset = TestHelper::createImageAsset();
        $storage->delete($asset->getRealFullPath());

        $asset = Asset::getById($asset->getId(), ['force' => true]);
        $asset->setFilename('renamed-' . $asset->getFilename());
        $asset->save();

        $this->assertSame(
            $asset->getRealFullPath(),
            Asset::getById($asset->getId(), ['force' => true])->getRealFullPath()
        );
    }

    public function testAssetCanBeRenamedTogetherWithNewData(): void
    {
        $storage = $this->replaceAssetStorage($this->failWhenRequested(...));
        $asset = TestHelper::createImageAsset();
        $oldPath = $asset->getRealFullPath();
        $newContent = file_get_contents(TestHelper::resolveFilePath('assets/images/image4.jpg'));

        // the new data is written to the new path directly, so there is no file left to move
        $asset->setData($newContent);
        $asset->setFilename('renamed-' . $asset->getFilename());
        $asset->save();

        $this->assertSame($newContent, $storage->read($asset->getRealFullPath()));
        $this->assertFalse($storage->fileExists($oldPath));
    }

    private function failWhenRequested(string $source, string $destination): void
    {
        if ($this->failMoves) {
            throw UnableToMoveFile::fromLocationTo($source, $destination);
        }
    }
}
