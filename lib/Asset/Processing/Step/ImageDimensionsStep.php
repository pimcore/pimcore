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

use Exception;
use Pimcore\Asset\Processing\AbstractAssetProcessingStep;
use Pimcore\Asset\Processing\AssetProcessingContext;
use Pimcore\Model\Asset;
use Psr\Log\LoggerInterface;

/**
 * Reads the dimensions of an image.
 *
 * @internal
 */
final class ImageDimensionsStep extends AbstractAssetProcessingStep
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
        return $asset instanceof Asset\Image;
    }

    public function compute(AssetProcessingContext $context): void
    {
        $image = $context->getAsset();
        if (!$image instanceof Asset\Image) {
            return;
        }

        // getDimensions() might fail, so assume `false` first
        $imageDimensionsCalculated = false;

        try {
            // getDimensions(force: true) would persist all custom settings of this stale instance
            $path = $image->getLocalFile();
            $dimensions = $path ? $image->getDimensionsFromFile($path) : null;
            if ($dimensions && $dimensions['width']) {
                $image->setCustomSetting('imageWidth', $dimensions['width']);
                $image->setCustomSetting('imageHeight', $dimensions['height']);
                $imageDimensionsCalculated = true;
            }
        } catch (Exception $e) {
            $this->logger->warning('Problem getting the dimensions of the image with ID ' . $image->getId());
        }

        // this is to be downward compatible so that the controller can check if the dimensions are already calculated
        // and also to just do the calculation once, because the calculation can fail, an then the controller tries to
        // calculate the dimensions on every request an also will create a version, ...
        $image->setCustomSetting('imageDimensionsCalculated', $imageDimensionsCalculated);

        $context->computed('imageWidth', 'imageHeight', 'imageDimensionsCalculated');
        $context->requestSave();
    }
}
