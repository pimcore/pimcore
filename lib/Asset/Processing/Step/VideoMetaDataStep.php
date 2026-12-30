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

namespace Pimcore\Asset\Processing\Step;

use Pimcore\Asset\Processing\AbstractAssetProcessingStep;
use Pimcore\Asset\Processing\AssetProcessingContext;
use Pimcore\Model\Asset;
use Pimcore\Video as VideoAdapter;
use Psr\Log\LoggerInterface;
use function sprintf;

/**
 * Reads the duration, the dimensions and the spherical meta data of a video.
 *
 * @internal
 */
final class VideoMetaDataStep extends AbstractAssetProcessingStep
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public static function getDefaultPriority(): int
    {
        return 200;
    }

    public function supports(Asset $asset): bool
    {
        return $asset instanceof Asset\Video;
    }

    public function compute(AssetProcessingContext $context): void
    {
        $video = $context->getAsset();
        if (!$video instanceof Asset\Video) {
            return;
        }

        if (VideoAdapter::isAvailable()) {
            $this->processVideoMetaData($video);
        } else {
            // no adapter (e.g. ffmpeg not installed in this worker) says nothing about the file itself - don't mark
            // it as failed, otherwise its metadata would never be read again once an adapter is available
            $this->logger->warning(sprintf(
                'Skipped reading duration and dimensions of video asset %s: no video adapter is available',
                $video->getId()
            ));
        }

        $video->removeCustomSetting('SphericalMetaData');
        $sphericalMetaData = $video->getSphericalMetaDataFromBackend();
        if ($sphericalMetaData) {
            $video->setCustomSetting('SphericalMetaData', $sphericalMetaData);
        }

        $context->computed('duration', 'videoWidth', 'videoHeight', 'SphericalMetaData');
        $context->requestSave();
    }

    private function processVideoMetaData(Asset\Video $asset): void
    {
        $failed = true;

        if ($duration = $asset->getDurationFromBackend()) {
            $asset->setCustomSetting('duration', $duration);
            if ($dimensions = $asset->getDimensionsFromBackend()) {
                $asset->setCustomSetting('videoWidth', $dimensions['width']);
                $asset->setCustomSetting('videoHeight', $dimensions['height']);
                $failed = false;
            }
        }

        if ($failed) {
            $asset->setCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED, true);
            $asset->removeCustomSetting('duration');
            $asset->removeCustomSetting('videoWidth');
            $asset->removeCustomSetting('videoHeight');
        }
    }
}
