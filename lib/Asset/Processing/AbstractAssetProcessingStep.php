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

/**
 * Base class for steps that only need one of the two phases.
 *
 * @internal
 */
abstract class AbstractAssetProcessingStep implements AssetProcessingStepInterface
{
    public static function getDefaultPriority(): int
    {
        return 0;
    }

    public function compute(AssetProcessingContext $context): void
    {
    }

    public function afterPersist(AssetProcessingContext $context): void
    {
    }
}
