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
 * Generates the low quality preview of an image.
 *
 * @internal
 */
final class LowQualityPreviewStep extends AbstractAssetProcessingStep
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public static function getDefaultPriority(): int
    {
        return 0;
    }

    public function supports(Asset $asset): bool
    {
        return $asset instanceof Asset\Image;
    }

    public function afterPersist(AssetProcessingContext $context): void
    {
        $image = $context->getCurrentAsset();
        if (!$image instanceof Asset\Image) {
            return;
        }

        try {
            $image->generateLowQualityPreview();
        } catch (Exception $e) {
            $this->logger->warning($e->getMessage());
        }
    }
}
