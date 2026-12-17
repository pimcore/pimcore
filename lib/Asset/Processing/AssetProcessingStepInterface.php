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

use Pimcore\Model\Asset;

/**
 * A unit of work of the asset update task (`Pimcore\Messenger\Handler\AssetUpdateTasksHandler`), such as reading the
 * dimensions of an image or generating its preview thumbnail. Register an implementation as a service with the tag
 * {@see self::TAG}; the steps run in the order of their priority (higher first, see {@see self::getDefaultPriority()}
 * or the `priority` attribute of the tag).
 *
 * A step runs in two phases, both of which only run for assets the step {@see self::supports()}:
 *
 * 1. {@see self::compute()} derives values and writes them onto the asset of the context as custom settings. It must
 *    not save the asset: the handler stores the settings of all steps together in one save.
 * 2. {@see self::afterPersist()} runs after that save, with the current state of the asset, for work that needs the
 *    saved asset (generating thumbnails, for example).
 *
 * Both phases may run more than once for the same asset (a failed message is retried), so a step must be idempotent.
 * An exception of one step does not keep the other steps from running; it is logged, and rethrown after the last step
 * so that the message is retried.
 *
 * @internal
 */
interface AssetProcessingStepInterface
{
    public const TAG = 'pimcore.asset_processing_step';

    /**
     * Used as the order of the step when its tag does not set a `priority`: higher runs first.
     */
    public static function getDefaultPriority(): int;

    public function supports(Asset $asset): bool;

    public function compute(AssetProcessingContext $context): void;

    public function afterPersist(AssetProcessingContext $context): void;
}
