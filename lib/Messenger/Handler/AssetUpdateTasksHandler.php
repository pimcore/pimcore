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

use Exception;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Model\Asset;
use Pimcore\Model\Version;
use Pimcore\Video as VideoAdapter;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use function sprintf;

/**
 * @internal
 */
class AssetUpdateTasksHandler
{
    private const EMBEDDED_METADATA_SETTINGS = ['embeddedMetaData', 'embeddedMetaDataExtracted'];

    public function __construct(
        protected LoggerInterface $logger,
        protected LongRunningHelper $longRunningHelper,
        protected LockFactory $lockFactory
    ) {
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
            if ($asset instanceof Asset\Image) {
                $this->processImage($asset);
            } elseif ($asset instanceof Asset\Document) {
                $this->processDocument($asset, $hadProcessingFailure);
            } elseif ($asset instanceof Asset\Video) {
                $this->processVideo($asset);
            } elseif ($asset instanceof Asset\Font) {
                $this->processFont($asset, $hadProcessingFailure);
            }
        } finally {
            // release the queue lock and clean up temporary files even if processing failed
            $this->longRunningHelper->deleteTemporaryFiles();
            $this->lockFactory->createLock($asset->getUpdateQueueLockId())->release();
        }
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

    private function processDocument(Asset\Document $asset, bool $hadProcessingFailure = false): void
    {
        // checkIfPdfContainsJS() records the scan status on the asset, so a save is
        // required to persist it. The $save flag defers that save until after the
        // (optional) page-count processing and thumbnail generation, so at most one
        // save happens - and none at all when nothing changed.
        $save = $asset->getMimeType() === 'application/pdf' && $asset->checkIfPdfContainsJS();

        // Clearing a persisted processing-failure marker is itself a change worth saving.
        // Ordered after the scan on purpose: || short-circuits, and the scan has to run.
        $save = $hadProcessingFailure || $save;

        if ($asset->isPageCountProcessingEnabled()) {
            $pageCount = $asset->getCustomSetting('document_page_count');
            if (!$pageCount || $pageCount === 'failed') {
                if (!$asset->processPageCount() || $asset->getCustomSetting('document_page_count') === 'failed') {
                    $asset->setCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED, true);
                    $this->logger->warning(sprintf('Failed processing page count for document asset %s.', $asset->getId()));
                }

                $save = true;
            }
        }

        if ($save) {
            $asset = $this->saveComputedSettings(
                $asset,
                [Asset\Document::CUSTOM_SETTING_PDF_SCAN_STATUS, 'document_page_count']
            );
        } else {
            $asset = $this->loadCurrentState($asset->getId());
        }

        if (!$asset instanceof Asset\Document) {
            return;
        }

        if ($asset->isThumbnailsEnabled() && !$asset->getCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED)) {
            $asset->getImageThumbnail(Asset\Image\Thumbnail\Config::getPreviewConfig())->generate(false);
        }
    }

    private function processFont(Asset\Font $asset, bool $hadProcessingFailure = false): void
    {
        if ($asset->isThumbnailsEnabled()) {
            $asset->getImageThumbnail(Asset\Image\Thumbnail\Config::getPreviewConfig())->generate(false);
        }

        // nothing else is stored for fonts, a save is only needed to persist clearing a previous processing-failure marker
        if ($hadProcessingFailure) {
            $this->saveAsset($asset);
        }
    }

    private function processVideo(Asset\Video $asset): void
    {
        if (VideoAdapter::isAvailable()) {
            $this->processVideoMetaData($asset);
        } else {
            // no adapter (e.g. ffmpeg not installed in this worker) says nothing about the file itself - don't mark
            // it as failed, otherwise its metadata would never be read again once an adapter is available
            $this->logger->warning(sprintf(
                'Skipped reading duration and dimensions of video asset %s: no video adapter is available',
                $asset->getId()
            ));
        }

        $asset->removeCustomSetting('SphericalMetaData');
        $sphericalMetaData = $asset->getSphericalMetaDataFromBackend();
        if ($sphericalMetaData) {
            $asset->setCustomSetting('SphericalMetaData', $sphericalMetaData);
        }

        $asset->handleEmbeddedMetaData();
        $asset = $this->saveComputedSettings($asset, [
            'duration',
            'videoWidth',
            'videoHeight',
            'SphericalMetaData',
            ...self::EMBEDDED_METADATA_SETTINGS,
        ]);
        if (!$asset instanceof Asset\Video) {
            return;
        }

        if ($asset->getCustomSetting('videoWidth') && $asset->getCustomSetting('videoHeight')) {
            $asset->getImageThumbnail(Asset\Image\Thumbnail\Config::getPreviewConfig())->generate(false);
        }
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

    private function processImage(Asset\Image $image): void
    {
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
        $image->handleEmbeddedMetaData();
        $image = $this->saveComputedSettings($image, [
            'imageWidth',
            'imageHeight',
            'imageDimensionsCalculated',
            ...self::EMBEDDED_METADATA_SETTINGS,
        ]);
        if (!$image instanceof Asset\Image) {
            return;
        }

        // generating the thumbnails must be after saving the image, because otherwise the generated
        // thumbnail would be invalidated on the next call, because it's older than the modification date of the asset
        $image->getThumbnail(Asset\Image\Thumbnail\Config::getPreviewConfig())->generate(false);

        try {
            $image->generateLowQualityPreview();
        } catch (Exception $e) {
            $this->logger->warning($e->getMessage());
        }
    }
}
