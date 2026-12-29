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

use Pimcore\File;
use Pimcore\Model\Asset;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use Pimcore\Tool\Console;
use Pimcore\Tool\Storage;
use Pimcore\Video;
use Pimcore\Video\Adapter\Ffmpeg;
use ReflectionProperty;
use Symfony\Component\Process\Process;

/**
 * Regression tests for pimcore/platform-version#246 and pimcore/platform-version#694.
 *
 * When the original image could not be extracted from a video - because the video file is gone from
 * storage or because no video adapter is available - generate() used to bail out early, leaving an
 * empty path reference behind. getPath() then returned null, violating its `string` return type and
 * crashing with a TypeError instead of degrading to the "filetype not supported" placeholder.
 *
 * FFmpeg exits successfully without writing an image when asked for a frame beyond the end of the video.
 * saveImage() used to report that as success, so generate() read a temp file that did not exist and raised
 * "file_get_contents(...): Failed to open stream" before falling back to the placeholder.
 *
 * The preview position picked in the asset editor (custom setting image_thumbnail_time) is fractional. It used to
 * be cut to the full second when the frame was extracted, and again when a deferred thumbnail was delivered
 * (pimcore/pimcore#12751).
 *
 * The fixture, example.mp4, is a little over 3 seconds long: its last frame is at 3.12s, its audio ends at 3.32s.
 *
 * @group model.asset.video-image-thumbnail
 */
final class VideoImageThumbnailTest extends ModelTestCase
{
    private const PLACEHOLDER = '/bundles/pimcorecore/img/filetype-not-supported.svg';

    /**
     * 1x1 pixel
     */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private ?string $fakeFfmpeg = null;

    protected function tearDown(): void
    {
        TestHelper::clearThumbnailConfigurations();

        if ($this->fakeFfmpeg !== null) {
            $this->setFfmpegExecutable(null);
            unlink($this->fakeFfmpeg);
            $this->fakeFfmpeg = null;
        }

        parent::tearDown();
    }

    /**
     * A time offset is passed explicitly so that the test does not depend on getDuration(), which
     * would itself require a readable video file.
     */
    private function thumbnailOfVideoMissingOnStorage(): Asset\Video\ImageThumbnail
    {
        $asset = TestHelper::createVideoAsset();
        $config = TestHelper::createThumbnailConfigurationScaleByWidth();

        Storage::get('asset')->delete($asset->getRealFullPath());

        return new Asset\Video\ImageThumbnail($asset, $config, 1, null, false);
    }

    public function testGetPathReturnsPlaceholderWhenVideoIsMissingOnStorage(): void
    {
        $path = $this->thumbnailOfVideoMissingOnStorage()->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $this->assertSame(self::PLACEHOLDER, $path);
    }

    public function testGetPathReturnsPlaceholderForFrontendWhenVideoIsMissingOnStorage(): void
    {
        $path = $this->thumbnailOfVideoMissingOnStorage()->getPath(['deferredAllowed' => false, 'frontend' => true]);

        $this->assertSame(self::PLACEHOLDER, $path);
    }

    /**
     * The rest of the API built on top of the path reference has to stay usable as well - this is
     * what indexing (e.g. the generic data index) relies on.
     */
    public function testThumbnailStaysUsableWhenVideoIsMissingOnStorage(): void
    {
        $thumbnail = $this->thumbnailOfVideoMissingOnStorage();

        $this->assertFalse($thumbnail->exists());
        $this->assertSame('svg', $thumbnail->getFileExtension());
        $this->assertStringStartsWith('image/svg', $thumbnail->getMimeType());
        $this->assertNull($thumbnail->getFileSize());
    }

    /**
     * An incomplete path reference must never resolve to null either, no matter how it came to be.
     */
    public function testConvertToWebPathFallsBackToPlaceholderForEmptyPathReference(): void
    {
        $thumbnail = new Asset\Video\ImageThumbnail(null);

        foreach ([true, false] as $frontend) {
            $this->assertSame(
                self::PLACEHOLDER,
                TestHelper::callMethod($thumbnail, 'convertToWebPath', [[], $frontend])
            );
        }
    }

    public function testSaveImageReportsWhetherAnImageWasWritten(): void
    {
        $this->skipUnlessFfmpegIsAvailable();

        $adapter = (new Ffmpeg())->load(TestHelper::createVideoAsset()->getLocalFile());

        $frameWithinVideo = File::getLocalTempFilePath('png');
        $this->assertTrue($adapter->saveImage($frameWithinVideo, 1));
        $this->assertGreaterThan(0, filesize($frameWithinVideo));

        $frameBeyondEnd = File::getLocalTempFilePath('png');
        $this->assertFalse($adapter->saveImage($frameBeyondEnd, 60));
        $this->assertFileDoesNotExist($frameBeyondEnd);
    }

    public function testSaveImageRemovesAndRejectsAnEmptyFile(): void
    {
        $stub = File::getLocalTempFilePath('sh');
        file_put_contents($stub, "#!/bin/sh\nfor last; do :; done\n: > \"\$last\"\n");
        chmod($stub, 0700);

        $adapter = (new class() extends Ffmpeg {
            public static string $cli = '';

            public static function getFfmpegCli(): false|string
            {
                return self::$cli;
            }
        })->load(TestHelper::createVideoAsset()->getLocalFile());
        $adapter::$cli = $stub;

        $emptyFrame = File::getLocalTempFilePath('png');

        try {
            $this->assertFalse($adapter->saveImage($emptyFrame, 1));
            $this->assertFileDoesNotExist($emptyFrame);
        } finally {
            unlink($stub);
        }
    }

    public function testThumbnailOfFrameBeyondEndFallsBackToPlaceholderWithoutWarning(): void
    {
        $this->skipUnlessFfmpegIsAvailable();

        $thumbnail = new Asset\Video\ImageThumbnail(
            TestHelper::createVideoAsset(),
            TestHelper::createThumbnailConfigurationScaleByWidth(),
            60,
            null,
            false
        );

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        }, E_WARNING);

        try {
            $path = $thumbnail->getPath(['deferredAllowed' => false, 'frontend' => false]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame(self::PLACEHOLDER, $path);
    }

    public function testStoredPreviewPositionIsExtractedWithSubSecondPrecision(): void
    {
        $this->useFakeFfmpeg();

        $asset = $this->createVideoWithPreviewPosition(1.5);
        $path = $this->previewImage($asset)->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $this->assertStringContainsString('~-~time-1500ms.', $path);
        $this->assertStringEndsWith('frame@1.5', $this->readOriginalImage($asset, 'time_1500ms.png'));
    }

    /**
     * The frontend gets the URL of a deferred thumbnail, the image is only generated when that URL is requested.
     */
    public function testDeferredThumbnailIsDeliveredWithSubSecondPrecision(): void
    {
        $this->useFakeFfmpeg();

        $asset = $this->createVideoWithPreviewPosition(1.5);
        $path = $this->previewImage($asset, true)->getPath(['frontend' => false]);
        $this->assertFalse(Storage::get('thumbnail')->fileExists($path));

        // the original image is written as soon as the URL is built, delivery has to work without it as well
        Storage::get('asset_cache')->delete($this->originalImagePath($asset, 'time_1500ms.png'));

        $this->assertNotNull(Asset\Service::getStreamedResponseByUri($path));

        // the image is stored under the requested path, so the next request is answered from the storage
        $this->assertTrue(Storage::get('thumbnail')->fileExists($path));
        $this->assertStringEndsWith('frame@1.5', $this->readOriginalImage($asset, 'time_1500ms.png'));
    }

    /**
     * The position has to be found in front of the high-resolution suffix, second 1 used to be delivered instead.
     *
     * @dataProvider highResolutionProvider
     */
    public function testDeferredHighResolutionThumbnailIsDeliveredAtItsPosition(
        float|int $position,
        string $expectedSuffix,
        string $expectedOriginalImage,
        string $expectedFrame
    ): void {
        $this->useFakeFfmpeg();

        $asset = $this->createVideoWithPreviewPosition($position);
        $config = clone TestHelper::createThumbnailConfigurationScaleByWidth();
        $config->setHighResolution(2);

        $path = $asset->getImageThumbnail($config)->getPath(['frontend' => false]);
        $this->assertStringContainsString($expectedSuffix, $path);

        Storage::get('asset_cache')->delete($this->originalImagePath($asset, $expectedOriginalImage));

        $this->assertNotNull(Asset\Service::getStreamedResponseByUri($path));
        $this->assertSame([$expectedOriginalImage], $this->listOriginalImages($asset));
        $this->assertStringEndsWith($expectedFrame, $this->readOriginalImage($asset, $expectedOriginalImage));
    }

    /**
     * @return array<string, array{float|int, string, string, string}>
     */
    public static function highResolutionProvider(): array
    {
        return [
            'sub-second position' => [1.5, '~-~time-1500ms@2x.', 'time_1500ms.png', 'frame@1.5'],
            'full second' => [2, '~-~time-2@2x.', 'time_2.png', 'frame@2'],
        ];
    }

    /**
     * The URL is user input: only the stored position may be extracted with sub-second precision, otherwise every
     * made-up position would write another image.
     */
    public function testMadeUpSubSecondPositionInUrlDeliversTheStoredPosition(): void
    {
        $this->useFakeFfmpeg();

        $asset = $this->createVideoWithPreviewPosition(1.5);
        $path = $this->previewImage($asset, true)->getPath(['frontend' => false]);
        $madeUpPath = str_replace('time-1500ms.', 'time-2345ms.', $path);
        $this->assertNotSame($path, $madeUpPath);

        $this->assertNotNull(Asset\Service::getStreamedResponseByUri($madeUpPath));

        $this->assertFalse(Storage::get('thumbnail')->fileExists($madeUpPath));
        $this->assertSame(['time_1500ms.png'], $this->listOriginalImages($asset));
    }

    /**
     * @dataProvider wholeSecondPositionProvider
     */
    public function testWholeSecondPositionKeepsItsFilename(int|float|string $position): void
    {
        $this->useFakeFfmpeg();

        $asset = $this->createVideoWithPreviewPosition($position);
        $path = $this->previewImage($asset)->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $this->assertStringContainsString('~-~time-2.', $path);
        $this->assertSame(['time_2.png'], $this->listOriginalImages($asset));
        $this->assertStringEndsWith('frame@2', $this->readOriginalImage($asset, 'time_2.png'));
    }

    /**
     * @return array<string, array{int|float|string}>
     */
    public static function wholeSecondPositionProvider(): array
    {
        return [
            'integer' => [2],
            'float' => [2.0],
            'numeric string' => ['2'],
        ];
    }

    public function testExplicitTimeOffsetWinsOverStoredPreviewPosition(): void
    {
        $this->useFakeFfmpeg();

        $asset = $this->createVideoWithPreviewPosition(1.5);
        $thumbnail = $asset->getImageThumbnail(TestHelper::createThumbnailConfigurationScaleByWidth(), 2);

        $this->assertStringContainsString(
            '~-~time-2.',
            $thumbnail->getPath(['deferredAllowed' => false, 'frontend' => false])
        );
    }

    /**
     * Rounding up could move the position behind the frame shown in the player, or to the next full second. There
     * may be no frame left in the video then.
     *
     * @dataProvider roundedPositionProvider
     */
    public function testStoredPreviewPositionIsRoundedDownToMilliseconds(float $position, string $expectedName): void
    {
        $this->useFakeFfmpeg();

        $asset = $this->createVideoWithPreviewPosition($position);
        $path = $this->previewImage($asset)->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $this->assertStringContainsString('~-~time-' . $expectedName . '.', $path);
    }

    /**
     * @return array<string, array{float, string}>
     */
    public static function roundedPositionProvider(): array
    {
        return [
            'more than half a millisecond' => [1.234567, '1234ms'],
            'just before a full second' => [0.999999, '999ms'],
            'exact milliseconds not representable as float' => [1.001, '1001ms'],
        ];
    }

    /**
     * The player reports the duration as its position when the video has ended. There is no frame left to extract
     * then, cutting the position to the full second used to hide that.
     *
     * @dataProvider positionBehindLastFrameProvider
     */
    public function testPreviewPositionBehindTheLastFrameFallsBackToTheFullSecond(
        float $lastFrame,
        float $position,
        string $expectedOriginalImage,
        string $expectedFrame
    ): void {
        $this->useFakeFfmpeg($lastFrame);

        $asset = $this->createVideoWithPreviewPosition($position);
        $path = $this->previewImage($asset)->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $this->assertNotSame(self::PLACEHOLDER, $path);
        $this->assertStringEndsWith($expectedFrame, $this->readOriginalImage($asset, $expectedOriginalImage));
    }

    /**
     * @return array<string, array{float, float, string, string}>
     */
    public static function positionBehindLastFrameProvider(): array
    {
        return [
            'end of the video' => [3.12, 3.320454, 'time_3320ms.png', 'frame@3'],
            'just before a full second' => [0.9, 0.999999, 'time_999ms.png', 'frame@0'],
        ];
    }

    /**
     * The image of another position must not be stored just because FFmpeg failed, e.g. because of a timeout.
     */
    public function testFailedExtractionDoesNotFallBackToTheFullSecond(): void
    {
        $this->useFakeFfmpeg(failingPosition: '1.5');

        $asset = $this->createVideoWithPreviewPosition(1.5);
        $path = $this->previewImage($asset)->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $this->assertSame(self::PLACEHOLDER, $path);
        $this->assertSame([], $this->listOriginalImages($asset));
    }

    /**
     * The tests above use a stand-in for FFmpeg, this one makes sure that FFmpeg really behaves like it.
     */
    public function testFfmpegExtractsTheFrameAtTheStoredPreviewPosition(): void
    {
        $this->skipUnlessFfmpegIsAvailable();

        $asset = $this->createVideoWithPreviewPosition(1.5);
        $this->previewImage($asset)->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $originalImage = $this->readOriginalImage($asset, 'time_1500ms.png');
        $this->assertSame($this->extractFrame($asset, '1.5'), $originalImage);
        $this->assertNotSame($this->extractFrame($asset, '1'), $originalImage);

        $asset = $this->createVideoWithPreviewPosition(3.320454);
        $this->previewImage($asset)->getPath(['deferredAllowed' => false, 'frontend' => false]);

        $this->assertSame($this->extractFrame($asset, '3'), $this->readOriginalImage($asset, 'time_3320ms.png'));
    }

    /**
     * Replaces the FFmpeg executable, so that the tests also run without FFmpeg. Like FFmpeg, the stand-in exits
     * successfully without writing an image if there is no frame at or after the position. The images it writes are
     * valid and end with the requested position ("frame@1.5").
     */
    private function useFakeFfmpeg(float $lastFrame = 3.12, string $failingPosition = 'none'): void
    {
        $script = <<<'SH'
            #!/bin/sh
            while [ $# -gt 1 ]; do
                if [ "$1" = '-ss' ]; then position=$2; fi
                shift
            done
            if [ "$position" = '%s' ]; then exit 1; fi
            if awk "BEGIN { exit !($position > %s) }"; then exit 0; fi
            echo '%s' | base64 -d > "$1"
            printf 'frame@%%s' "$position" >> "$1"
            SH;

        $this->fakeFfmpeg = File::getLocalTempFilePath('sh');
        file_put_contents($this->fakeFfmpeg, sprintf($script, $failingPosition, $lastFrame, self::PNG));
        chmod($this->fakeFfmpeg, 0700);

        $this->setFfmpegExecutable($this->fakeFfmpeg);
    }

    /**
     * @param string|null $path null looks FFmpeg up again
     */
    private function setFfmpegExecutable(?string $path): void
    {
        $executableCache = new ReflectionProperty(Console::class, 'executableCache');
        $executables = $executableCache->getValue();
        unset($executables['ffmpeg']);
        if ($path !== null) {
            $executables['ffmpeg'] = $path;
        }
        $executableCache->setValue(null, $executables);

        (new ReflectionProperty(Video::class, 'defaultAdapterInstance'))->setValue(null, null);
        (new ReflectionProperty(Video::class, 'defaultAdapterUnavailable'))->setValue(null, false);
    }

    private function createVideoWithPreviewPosition(int|float|string $position): Asset\Video
    {
        $asset = TestHelper::createVideoAsset();
        $asset->setCustomSetting('image_thumbnail_time', $position);
        $asset->save();

        return $asset;
    }

    private function previewImage(Asset\Video $asset, bool $deferred = false): Asset\Video\ImageThumbnail
    {
        return new Asset\Video\ImageThumbnail(
            $asset,
            TestHelper::createThumbnailConfigurationScaleByWidth(),
            null,
            null,
            $deferred
        );
    }

    private function originalImagePath(Asset\Video $asset, string $filename = ''): string
    {
        return sprintf(
            '%s/%d/image-thumb__%d__video_original_image/%s',
            rtrim($asset->getRealPath(), '/'),
            $asset->getId(),
            $asset->getId(),
            $filename
        );
    }

    private function readOriginalImage(Asset\Video $asset, string $filename): string
    {
        return Storage::get('asset_cache')->read($this->originalImagePath($asset, $filename));
    }

    /**
     * @return string[]
     */
    private function listOriginalImages(Asset\Video $asset): array
    {
        $filenames = [];
        foreach (Storage::get('asset_cache')->listContents($this->originalImagePath($asset)) as $item) {
            $filenames[] = basename($item->path());
        }

        return $filenames;
    }

    /**
     * Calls FFmpeg directly, so that the expected frame does not depend on the code under test.
     */
    private function extractFrame(Asset\Video $asset, string $position): string
    {
        $target = File::getLocalTempFilePath('png');
        (new Process([
            (string) Ffmpeg::getFfmpegCli(),
            '-ss', $position, '-i', $asset->getLocalFile(),
            '-vcodec', 'png', '-vframes', '1', '-vf', 'scale=iw*sar:ih',
            $target,
        ]))->mustRun();

        return (string) file_get_contents($target);
    }

    private function skipUnlessFfmpegIsAvailable(): void
    {
        if (!(new Ffmpeg())->isAvailable()) {
            $this->markTestSkipped('FFmpeg is not available');
        }
    }
}
