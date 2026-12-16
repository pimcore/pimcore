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
use function array_keys;

/**
 * State of one run of the asset update task, handed to every {@see AssetProcessingStepInterface}.
 *
 * @internal
 */
final class AssetProcessingContext
{
    /**
     * @var array<string, true>
     */
    private array $computedSettings = [];

    private bool $saveRequested = false;

    private ?Asset $currentAsset = null;

    public function __construct(
        private readonly Asset $asset,
        private readonly bool $hadProcessingFailure,
    ) {
    }

    /**
     * The asset as the update task loaded it. It may be stale by the time the steps run: write computed values onto it
     * with `setCustomSetting()` and name them with {@see self::computed()}, but do not save it.
     */
    public function getAsset(): Asset
    {
        return $this->asset;
    }

    /**
     * Whether the asset carried a persisted processing-failure marker when the update task started.
     */
    public function hadProcessingFailure(): bool
    {
        return $this->hadProcessingFailure;
    }

    /**
     * Names the custom settings this step has computed on the asset of the context, so that the handler copies them
     * onto the current state of the asset when it saves.
     */
    public function computed(string ...$settings): void
    {
        foreach ($settings as $setting) {
            $this->computedSettings[$setting] = true;
        }
    }

    /**
     * Asks for the computed settings to be saved. Without a request from any step (and without a persisted failure
     * marker to clear) the asset is not saved at all.
     */
    public function requestSave(): void
    {
        $this->saveRequested = true;
    }

    public function isSaveRequested(): bool
    {
        return $this->saveRequested;
    }

    /**
     * @return list<string>
     */
    public function getComputedSettings(): array
    {
        return array_keys($this->computedSettings);
    }

    /**
     * The saved state of the asset. Only set for {@see AssetProcessingStepInterface::afterPersist()}.
     */
    public function getCurrentAsset(): ?Asset
    {
        return $this->currentAsset;
    }

    public function setCurrentAsset(?Asset $currentAsset): void
    {
        $this->currentAsset = $currentAsset;
    }
}
