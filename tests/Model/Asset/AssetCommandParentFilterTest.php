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

use Pimcore\Bundle\CoreBundle\Command\Asset\AddToUpdateTaskQueueCommand;
use Pimcore\Bundle\CoreBundle\Command\Asset\GenerateChecksumCommand;
use Pimcore\Bundle\CoreBundle\Command\Asset\RemoveCustomSettingCommand;
use Pimcore\Bundle\CoreBundle\Command\LowQualityImagePreviewCommand;
use Pimcore\Bundle\CoreBundle\Command\ThumbnailsImageCommand;
use Pimcore\Bundle\CoreBundle\Command\ThumbnailsVideoCommand;
use Pimcore\Db;
use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Video\Thumbnail\Config as VideoThumbnailConfig;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * The `--parent` option of the asset commands selects exactly the assets below the given folder, also when the folder
 * name contains an apostrophe or a character which is a wildcard in a LIKE pattern.
 *
 * @group model.asset.asset
 */
final class AssetCommandParentFilterTest extends ModelTestCase
{
    private const FOLDER_PREFIX = "o'brien_media";

    /**
     * Differs from FOLDER_PREFIX only where the latter has the `_`, so it matches if `_` is not escaped
     */
    private const SIBLING_PREFIX = "o'brienXmedia";

    private const QUEUE_NAME = 'pimcore_asset_update';

    private const SETTING = 'parentFilterMarker';

    private const VIDEO_CONFIG = 'assettest_parent_filter_video';

    private Asset\Folder $folder;

    private Asset\Folder $sibling;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = uniqid();
        $this->folder = $this->createFolder(self::FOLDER_PREFIX . $suffix);
        $this->sibling = $this->createFolder(self::SIBLING_PREFIX . $suffix);
    }

    protected function tearDown(): void
    {
        VideoThumbnailConfig::getByName(self::VIDEO_CONFIG)?->delete();

        parent::tearDown();
    }

    public function testAddToUpdateTaskQueue(): void
    {
        $inside = $this->createImage($this->folder);
        $outside = $this->createImage($this->sibling);
        $this->clearQueue();

        $this->runCommand(new AddToUpdateTaskQueueCommand(), [
            '--parent' => (string) $this->folder->getId(),
            '--path-pattern' => 'brien',
        ]);

        $queuedIds = $this->fetchQueuedAssetIds();
        $this->assertContains($inside->getId(), $queuedIds);
        $this->assertNotContains($outside->getId(), $queuedIds);
    }

    public function testRemoveCustomSetting(): void
    {
        $inside = $this->createImageWithSetting($this->folder);
        $outside = $this->createImageWithSetting($this->sibling);

        $this->runCommand(new RemoveCustomSettingCommand(), [
            'name' => self::SETTING,
            '--parent' => (string) $this->folder->getId(),
            '--path-pattern' => 'brien',
        ]);

        $this->assertNull($this->reload($inside)->getCustomSetting(self::SETTING));
        $this->assertTrue($this->reload($outside)->getCustomSetting(self::SETTING));
    }

    public function testGenerateChecksum(): void
    {
        $inside = $this->createImage($this->folder);
        $outside = $this->createImage($this->sibling);

        $output = $this->runCommand(new GenerateChecksumCommand(), [
            '--parent' => (string) $this->folder->getId(),
            '--path-pattern' => 'brien',
        ]);

        $this->assertStringContainsString($inside->getRealFullPath(), $output);
        $this->assertStringNotContainsString($outside->getRealFullPath(), $output);
    }

    public function testLowQualityImagePreview(): void
    {
        $inside = $this->createImage($this->folder);
        $outside = $this->createImage($this->sibling);

        $output = $this->runCommand(new LowQualityImagePreviewCommand(), [
            '--parent' => (string) $this->folder->getId(),
            '--pathPattern' => 'brien',
            '--force' => true,
        ]);

        $this->assertStringContainsString($inside->getRealFullPath(), $output);
        $this->assertStringNotContainsString($outside->getRealFullPath(), $output);
    }

    public function testThumbnailsImageWithMultipleParents(): void
    {
        $secondFolder = $this->createFolder("d'angelo" . uniqid());
        $first = $this->createImage($this->folder);
        $second = $this->createImage($secondFolder);
        $this->createImage($this->sibling);

        $ids = $this->fetchAssetIds(new ThumbnailsImageCommand(), [
            '--parent' => $this->folder->getId() . ',' . $secondFolder->getId(),
            '--pathPattern' => '.',
            '--last-modified-since' => '2000-01-01 00:00:00',
            '--system' => true,
        ]);

        $this->assertEqualsCanonicalizing([$first->getId(), $second->getId()], $ids);
    }

    public function testThumbnailsVideo(): void
    {
        $config = new VideoThumbnailConfig();
        $config->setName(self::VIDEO_CONFIG);
        $config->save();

        $inside = $this->createVideo($this->folder);
        $this->createVideo($this->sibling);

        $ids = $this->fetchAssetIds(new ThumbnailsVideoCommand(), [
            '--parent' => (string) $this->folder->getId(),
        ]);

        $this->assertSame([$inside->getId()], $ids);
    }

    private function createFolder(string $key): Asset\Folder
    {
        $folder = TestHelper::createAssetFolder('', false);
        $folder->setFilename($key);
        $folder->save();

        return $folder;
    }

    private function createImage(Asset\Folder $parent): Asset\Image
    {
        $image = TestHelper::createImageAsset('', null, false);
        $image->setParent($parent);
        $image->save();

        return $image;
    }

    private function createImageWithSetting(Asset\Folder $parent): Asset\Image
    {
        $image = $this->createImage($parent);
        $image->setCustomSetting(self::SETTING, true);
        $image->getDao()->updateCustomSettings();

        return $image;
    }

    private function createVideo(Asset\Folder $parent): Asset\Video
    {
        $video = TestHelper::createVideoAsset('', null, false);
        $video->setParent($parent);
        $video->save();

        return $video;
    }

    private function reload(Asset $asset): Asset
    {
        return Asset::getById($asset->getId(), ['force' => true]);
    }

    private function runCommand(Command $command, array $input): string
    {
        $tester = new CommandTester($command);
        $tester->execute($input);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    /**
     * The thumbnail commands process their items in parallel child processes, so only the selection is checked
     *
     * @return int[]
     */
    private function fetchAssetIds(Command $command, array $parameters): array
    {
        $input = new ArrayInput($parameters, $command->getDefinition());
        $items = (new ReflectionMethod($command, 'fetchItems'))->invoke($command, $input, new NullOutput());

        $ids = array_map(static fn (string $item): int => (int) explode('~~~', $item)[0], $items);

        return array_values(array_unique($ids));
    }

    private function clearQueue(): void
    {
        $db = Db::get();
        if ($db->createSchemaManager()->tablesExist(['messenger_messages'])) {
            $db->delete('messenger_messages', ['queue_name' => self::QUEUE_NAME]);
        }
    }

    /**
     * @return int[]
     */
    private function fetchQueuedAssetIds(): array
    {
        $bodies = Db::get()->fetchFirstColumn(
            'SELECT body FROM messenger_messages WHERE queue_name = ?',
            [self::QUEUE_NAME]
        );

        $serializer = new PhpSerializer();
        $ids = [];
        foreach ($bodies as $body) {
            $message = $serializer->decode(['body' => $body])->getMessage();
            if ($message instanceof AssetUpdateTasksMessage) {
                $ids[] = $message->getId();
            }
        }

        return $ids;
    }
}
