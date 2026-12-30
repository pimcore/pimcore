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

namespace Pimcore\Messenger\Handler;

use Pimcore\Asset\Processing\AssetProcessingContext;
use Pimcore\Asset\Processing\AssetProcessingStepInterface;
use Pimcore\Asset\Processing\CoreAssetProcessingSteps;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Model\Asset;
use Pimcore\Model\Version;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;
use function sprintf;

/**
 * @internal
 */
class AssetUpdateTasksHandler
{
    /**
     * @var iterable<AssetProcessingStepInterface>
     */
    private iterable $steps;

    /**
     * @param iterable<AssetProcessingStepInterface>|null $steps the steps in the order they run: the services tagged
     * with {@see AssetProcessingStepInterface::TAG} in the container, the steps core ships when null
     */
    public function __construct(
        protected LoggerInterface $logger,
        protected LongRunningHelper $longRunningHelper,
        protected LockFactory $lockFactory,
        ?iterable $steps = null
    ) {
        $this->steps = $steps ?? CoreAssetProcessingSteps::create($logger);
    }

    public function __invoke(AssetUpdateTasksMessage $message): void
    {
        $asset = Asset::getById($message->getId());
        if (!$asset) {
            $this->logger->debug(sprintf('Asset with ID %s not found', $message->getId()));

            return;
        }
        $this->logger->debug(sprintf('Processing asset with ID %s | Path: %s', $asset->getId(), $asset->getRealFullPath()));

        // whether the marker was persisted matters below: clearing it here only reaches the
        // database if something in this run saves the asset
        $hadProcessingFailure = (bool) $asset->getCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED);
        $asset->removeCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED);

        try {
            $this->process($asset, $hadProcessingFailure);
        } finally {
            // release the queue lock and clean up temporary files even if processing failed
            $this->longRunningHelper->deleteTemporaryFiles();
            $this->lockFactory->createLock($asset->getUpdateQueueLockId())->release();
        }
    }

    /**
     * Runs the steps in two phases around one save: compute (the steps write values onto the loaded asset), save, and
     * afterPersist (work on the saved asset).
     *
     * A failing step does not keep the others from running: it is logged and the first failure is rethrown at the end,
     * so that the message is retried as it was when the processing was one block of code.
     */
    private function process(Asset $asset, bool $hadProcessingFailure): void
    {
        $steps = [];
        foreach ($this->steps as $step) {
            if ($step->supports($asset)) {
                $steps[] = $step;
            }
        }

        if ($steps === []) {
            return;
        }

        $context = new AssetProcessingContext($asset, $hadProcessingFailure);
        if ($hadProcessingFailure) {
            // clearing a persisted processing-failure marker is itself a change worth saving
            $context->requestSave();
        }

        $failure = null;
        foreach ($steps as $step) {
            try {
                $step->compute($context);
            } catch (Throwable $e) {
                $failure ??= $this->logStepFailure($step, $asset, $e);
            }
        }

        $current = $context->isSaveRequested()
            ? $this->saveComputedSettings($asset, $context->getComputedSettings())
            : $this->loadCurrentState($asset->getId());
        $context->setCurrentAsset($current);

        // the asset may have been deleted, or replaced by one of another type, while it was processed
        if ($current !== null && $current->getType() === $asset->getType()) {
            foreach ($steps as $step) {
                if (!$step->supports($current)) {
                    continue;
                }

                try {
                    $step->afterPersist($context);
                } catch (Throwable $e) {
                    $failure ??= $this->logStepFailure($step, $asset, $e);
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function logStepFailure(AssetProcessingStepInterface $step, Asset $asset, Throwable $e): Throwable
    {
        $this->logger->error(
            sprintf('Step %s of the update task of asset %s failed: %s', $step::class, $asset->getId(), $e->getMessage()),
            ['exception' => $e]
        );

        return $e;
    }

    /**
     * The asset may have changed or been deleted while it was processed: only the computed settings go onto its
     * current state.
     *
     * @param string[] $computedSettings
     */
    private function saveComputedSettings(Asset $processed, array $computedSettings): ?Asset
    {
        $current = $this->loadCurrentState($processed->getId());
        if (!$current) {
            $this->logger->debug(sprintf('Asset with ID %s was deleted during processing', $processed->getId()));

            return null;
        }

        // file not readable (e.g. moved before it was read): the values describe an empty placeholder
        if ($processed->isStreamPlaceholder()) {
            $this->logger->debug(sprintf('Asset with ID %s: file not readable during processing', $processed->getId()));

            return null;
        }

        foreach ([Asset::CUSTOM_SETTING_PROCESSING_FAILED, ...$computedSettings] as $key) {
            $value = $processed->getCustomSetting($key);
            if ($value === null) {
                $current->removeCustomSetting($key);
            } else {
                $current->setCustomSetting($key, $value);
            }
        }

        $this->saveAsset($current);

        return $current;
    }

    protected function loadCurrentState(int $id): ?Asset
    {
        return Asset::getById($id, ['force' => true]);
    }

    private function saveAsset(Asset $asset): void
    {
        // Version::disable() flips a process-wide flag, so the state it had before must be
        // restored - even if save() throws - otherwise versioning stays disabled for every
        // subsequent asset handled by this (long-running) worker.
        $versioningWasEnabled = Version::isEnabled();
        Version::disable();

        try {
            $asset->markFieldDirty('modificationDate'); // prevent modificationDate from being changed
            $asset->save();
        } finally {
            if ($versioningWasEnabled) {
                Version::enable();
            }
        }
    }
}
