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

namespace Pimcore\Asset\Processing;

use Pimcore\Asset\Processing\Step\DocumentMetaDataStep;
use Pimcore\Asset\Processing\Step\EmbeddedMetaDataStep;
use Pimcore\Asset\Processing\Step\ImageDimensionsStep;
use Pimcore\Asset\Processing\Step\LowQualityPreviewStep;
use Pimcore\Asset\Processing\Step\PreviewThumbnailStep;
use Pimcore\Asset\Processing\Step\VideoMetaDataStep;
use Psr\Log\LoggerInterface;
use function usort;

/**
 * The steps core ships, for code that creates the update task handler without the container. In the container they
 * are services tagged with {@see AssetProcessingStepInterface::TAG}, see `config/message_handler.yaml`.
 *
 * @internal
 */
final class CoreAssetProcessingSteps
{
    /**
     * @return list<AssetProcessingStepInterface> ordered by their default priority, higher first
     */
    public static function create(LoggerInterface $logger): array
    {
        $steps = [
            new ImageDimensionsStep($logger),
            new VideoMetaDataStep($logger),
            new DocumentMetaDataStep($logger),
            new EmbeddedMetaDataStep(),
            new PreviewThumbnailStep(),
            new LowQualityPreviewStep($logger),
        ];

        // usort() is stable: steps of the same priority keep the order above
        usort(
            $steps,
            static fn (AssetProcessingStepInterface $a, AssetProcessingStepInterface $b): int => $b::getDefaultPriority() <=> $a::getDefaultPriority()
        );

        return $steps;
    }
}
