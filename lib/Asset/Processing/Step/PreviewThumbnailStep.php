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

/**
 * Generates the preview thumbnail of an image, a video or a document.
 *
 * Runs after the save: a thumbnail generated before it would be invalidated on the next call, because it is older than
 * the modification date of the asset.
 *
 * @internal
 */
final class PreviewThumbnailStep extends AbstractAssetProcessingStep
{
    public static function getDefaultPriority(): int
    {
        return 100;
    }

    public function supports(Asset $asset): bool
    {
        return $asset instanceof Asset\Image || $asset instanceof Asset\Video || $asset instanceof Asset\Document;
    }

    public function afterPersist(AssetProcessingContext $context): void
    {
        $asset = $context->getCurrentAsset();

        if ($asset instanceof Asset\Image) {
            $asset->getThumbnail(Asset\Image\Thumbnail\Config::getPreviewConfig())->generate(false);
        } elseif ($asset instanceof Asset\Video) {
            if ($asset->getCustomSetting('videoWidth') && $asset->getCustomSetting('videoHeight')) {
                $asset->getImageThumbnail(Asset\Image\Thumbnail\Config::getPreviewConfig())->generate(false);
            }
        } elseif ($asset instanceof Asset\Document) {
            if ($asset->isThumbnailsEnabled() && !$asset->getCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED)) {
                $asset->getImageThumbnail(Asset\Image\Thumbnail\Config::getPreviewConfig())->generate(false);
            }
        }
    }
}
