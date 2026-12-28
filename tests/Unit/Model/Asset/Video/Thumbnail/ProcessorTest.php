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

namespace Pimcore\Tests\Unit\Model\Asset\Video\Thumbnail;

use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Video\Thumbnail\Config;
use Pimcore\Model\Asset\Video\Thumbnail\Processor;
use Pimcore\Model\Tool\TmpStore;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use Pimcore\Video\Adapter\Ffmpeg;
use ReflectionProperty;

/**
 * @internal
 */
class ProcessorTest extends TestCase
{
    protected function needsDb(): bool
    {
        return true;
    }

    protected function tearDown(): void
    {
        TestHelper::cleanUp();
        parent::tearDown();
    }

    public function testFailingAdapterMarksConversionAsError(): void
    {
        $asset = TestHelper::createVideoAsset('processor_error_');

        // a persisted configuration that bypassed save-time validation
        $config = new Config();
        $config->setName('processor_error_cfg');
        $config->setAudioBitrate(64);
        $config->setVideoBitrate(300);
        (new ReflectionProperty(Config::class, 'items'))->setValue($config, [
            ['method' => 'colorChannelMixer', 'arguments' => ['effect' => '.5:0,metadata=mode=print:file=/tmp/x']],
        ]);

        $converter = new Ffmpeg();
        $converter->setFormat('mp4');
        $converter->setDestinationFile(sys_get_temp_dir() . '/processor-error-test.mp4');
        $converter->setStorageFile('processor-error-test.mp4');

        $processor = new Processor();
        $processor->setProcessId('processor-error-test');
        $processor->setAssetId($asset->getId());
        $processor->setConfig($config);
        (new ReflectionProperty(Processor::class, 'queue'))->setValue($processor, [$converter]);
        $processor->save();

        Processor::execute('processor-error-test', $asset->getId());

        $reloaded = Asset::getById($asset->getId(), ['force' => true]);
        $setting = $reloaded->getCustomSetting('thumbnails');
        $this->assertIsArray($setting);
        $this->assertSame('error', $setting['processor_error_cfg']['status'] ?? null);

        TmpStore::delete('video-job-processor-error-test');
    }
}
