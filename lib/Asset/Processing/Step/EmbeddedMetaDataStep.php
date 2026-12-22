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
 * Extracts the embedded meta data of an image or a video.
 *
 * @internal
 */
final class EmbeddedMetaDataStep extends AbstractAssetProcessingStep
{
    public const SETTINGS = ['embeddedMetaData', 'embeddedMetaDataExtracted'];

    public static function getDefaultPriority(): int
    {
        return 100;
    }

    public function supports(Asset $asset): bool
    {
        return $asset instanceof Asset\Image || $asset instanceof Asset\Video;
    }

    public function compute(AssetProcessingContext $context): void
    {
        $asset = $context->getAsset();
        if (!$asset instanceof Asset\Image && !$asset instanceof Asset\Video) {
            return;
        }

        $asset->handleEmbeddedMetaData();

        $context->computed(...self::SETTINGS);
        $context->requestSave();
    }
}
