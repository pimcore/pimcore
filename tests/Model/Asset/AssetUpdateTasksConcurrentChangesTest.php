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

use Pimcore;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Messenger\Handler\AssetUpdateTasksHandler;
use Pimcore\Model\Asset;
use Pimcore\Model\Element\Service;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;

/**
 * Regression tests for pimcore/platform-version#904: changes made while an asset is processed after its upload must
 * survive the processing, and an asset deleted meanwhile must stay deleted.
 *
 * The processing loads the asset when it starts. A change made while it runs is simulated by saving another instance
 * of the asset and handing the instance loaded before that change to the handler (via the runtime cache).
 *
 * @group model.asset.update-tasks
 */
final class AssetUpdateTasksConcurrentChangesTest extends ModelTestCase
{
    private const IMAGE_DIMENSION_SETTINGS = ['imageWidth', 'imageHeight', 'imageDimensionsCalculated'];

    public function testTitleAddedDuringProcessingIsKept(): void
    {
        $image = $this->createImageWithoutDimensions();

        $this->processWhileChanged($image, function (Asset $current): void {
            $current->addMetadata('title', 'input', 'Title set during processing');
            $current->save();
        });

        $this->assertSame('Title set during processing', $this->reload($image)->getMetadata('title'));
    }

    public function testRenameDuringProcessingIsKept(): void
    {
        $image = $this->createImageWithoutDimensions();
        $filename = 'renamed-during-processing-' . uniqid() . '.jpg';

        $this->processWhileChanged($image, function (Asset $current) use ($filename): void {
            $current->setFilename($filename);
            $current->save();
        });

        $reloaded = $this->reload($image);
        $this->assertSame($filename, $reloaded->getFilename());
        // the processing read the old path: its values must not be stored
        $this->assertNotSame(false, $reloaded->getCustomSetting('imageDimensionsCalculated'));
    }

    public function testFocalPointSetDuringProcessingIsKept(): void
    {
        $image = $this->createImageWithoutDimensions();

        $this->processWhileChanged($image, function (Asset $current): void {
            $current->setCustomSetting('focalPointX', 25.0);
            $current->setCustomSetting('focalPointY', 75.0);
            $current->save();
        });

        $reloaded = $this->reload($image);
        $this->assertEquals(25.0, $reloaded->getCustomSetting('focalPointX'));
        $this->assertEquals(75.0, $reloaded->getCustomSetting('focalPointY'));
    }

    public function testAssetDeletedDuringProcessingStaysDeleted(): void
    {
        $image = $this->createImageWithoutDimensions();

        $this->processWhileChanged($image, function (Asset $current): void {
            $current->delete();
        });

        $this->assertNull(Asset::getById($image->getId(), ['force' => true]));
        $this->assertFalse(Db::get()->fetchOne('SELECT id FROM assets WHERE id = ?', [$image->getId()]));
    }

    public function testComputedValuesAreStoredAlongsideTheChange(): void
    {
        $image = $this->createImageWithoutDimensions();

        $this->processWhileChanged($image, function (Asset $current): void {
            $current->addMetadata('title', 'input', 'Title set during processing');
            $current->save();
        });

        $reloaded = $this->reload($image);
        $this->assertGreaterThan(0, $reloaded->getCustomSetting('imageWidth'));
        $this->assertGreaterThan(0, $reloaded->getCustomSetting('imageHeight'));
        $this->assertTrue($reloaded->getCustomSetting('imageDimensionsCalculated'));
    }

    public function testTitleAddedDuringVideoProcessingIsKept(): void
    {
        $video = TestHelper::createVideoAsset();

        $this->processWhileChanged($video, function (Asset $current): void {
            $current->addMetadata('title', 'input', 'Title set during processing');
            $current->save();
        });

        $this->assertSame('Title set during processing', $this->reload($video)->getMetadata('title'));
    }

    /**
     * @param callable(Asset): void $change made on another instance after the processing has loaded the asset
     */
    private function processWhileChanged(Asset $asset, callable $change): void
    {
        $loadedByProcessing = Asset::getById($asset->getId(), ['force' => true]);
        $this->assertInstanceOf(Asset::class, $loadedByProcessing);

        $current = Asset::getById($asset->getId(), ['force' => true]);
        $this->assertInstanceOf(Asset::class, $current);
        $change($current);

        RuntimeCache::set(Service::getElementCacheTag('asset', $asset->getId()), $loadedByProcessing);

        $handler = new AssetUpdateTasksHandler(
            new NullLogger(),
            Pimcore::getContainer()->get(LongRunningHelper::class),
            Pimcore::getContainer()->get(LockFactory::class)
        );
        $handler(new AssetUpdateTasksMessage($asset->getId()));
    }

    private function createImageWithoutDimensions(): Asset\Image
    {
        $image = TestHelper::createImageAsset();

        // the update task (if it ran on save) may already have stored the dimensions - start from a clean state
        foreach (self::IMAGE_DIMENSION_SETTINGS as $key) {
            $image->removeCustomSetting($key);
        }
        $image->getDao()->updateCustomSettings();

        return $image;
    }

    private function reload(Asset $asset): Asset
    {
        $reloaded = Asset::getById($asset->getId(), ['force' => true]);
        $this->assertInstanceOf(Asset::class, $reloaded);

        return $reloaded;
    }
}
