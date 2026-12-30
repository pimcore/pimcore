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
use Psr\Log\LoggerInterface;
use function sprintf;

/**
 * Scans PDF documents for JavaScript and counts the pages of a document.
 *
 * @internal
 */
final class DocumentMetaDataStep extends AbstractAssetProcessingStep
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
        return $asset instanceof Asset\Document;
    }

    public function compute(AssetProcessingContext $context): void
    {
        $asset = $context->getAsset();
        if (!$asset instanceof Asset\Document) {
            return;
        }

        // checkIfPdfContainsJS() records the scan status on the asset, so a save is required to persist it. The save
        // is requested here and done by the handler after all steps, so at most one save happens - and none at all
        // when nothing changed.
        if ($asset->getMimeType() === 'application/pdf' && $asset->checkIfPdfContainsJS()) {
            $context->requestSave();
        }

        if ($asset->isPageCountProcessingEnabled()) {
            $pageCount = $asset->getCustomSetting('document_page_count');
            if (!$pageCount || $pageCount === 'failed') {
                if (!$asset->processPageCount() || $asset->getCustomSetting('document_page_count') === 'failed') {
                    $asset->setCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED, true);
                    $this->logger->warning(sprintf('Failed processing page count for document asset %s.', $asset->getId()));
                }

                $context->requestSave();
            }
        }

        $context->computed(Asset\Document::CUSTOM_SETTING_PDF_SCAN_STATUS, 'document_page_count');
    }
}
