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

namespace Pimcore\Model\Asset\Thumbnail;

use Exception;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use Pimcore;
use Pimcore\Config as PimcoreConfig;
use Pimcore\File;
use Pimcore\Helper\TemporaryFileHelperTrait;
use Pimcore\Logger;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\Asset\Image\Thumbnail\Config;
use Pimcore\Model\Asset\Image\Thumbnail\Processor;
use Pimcore\Tool;
use Pimcore\Tool\Storage;
use Symfony\Component\Mime\MimeTypes;

trait ImageThumbnailTrait
{
    use TemporaryFileHelperTrait;

    /**
     * @internal
     *
     */
    protected ?Asset $asset = null;

    /**
     * @internal
     *
     */
    protected ?Config $config = null;

    /**
     * @internal
     *
     */
    protected array $pathReference = [];

    /**
     * @internal
     *
     */
    protected ?int $width = null;

    /**
     * @internal
     *
     */
    protected ?int $height = null;

    /**
     * @internal
     *
     */
    protected ?int $realWidth = null;

    /**
     * @internal
     *
     */
    protected ?int $realHeight = null;

    /**
     * @internal
     *
     */
    protected ?string $mimetype = null;

    /**
     * @internal
     *
     */
    protected bool $deferred = true;

    private static array $supportedFormats = [];

    /**
     * @return null|resource
     *
     * @throws UnableToReadFile if the file exists but cannot be read, or if its existence cannot be determined
     */
    public function getStream()
    {
        $pathReference = $this->getPathReference(false);
        if ($pathReference['type'] === 'asset') {
            return $this->asset->getStream();
        } elseif (isset($pathReference['storagePath'])) {
            $storage = $this->getThumbnailStorage();

            try {
                return $storage->readStream($pathReference['storagePath']);
            } catch (UnableToReadFile $e) {
                if ($this->existsOnStorageAfterFailedRead($storage, $pathReference['storagePath'])) {
                    // reading failed although the file still exists (e.g. permission, I/O or backend
                    // availability problems) - not a stale reference, so keep the status cache intact
                    throw $e;
                }

                Logger::warning($e->getMessage());

                // the file is missing from the thumbnail storage although the path reference claims
                // it exists, e.g. because of a stale entry in the thumbnail status cache. Invalidate
                // the entry so the thumbnail is regenerated on the next request instead of failing again.
                if (($cacheOwner = $this->getThumbnailStatusCacheOwner()) && $this->config) {
                    $cacheOwner->getDao()->deleteFromThumbnailCache($this->config->getName(), basename($pathReference['storagePath']));
                }

                // the path reference claiming the file exists is memoized on this (potentially
                // reused) instance, reset it so subsequent calls like exists() or getPath()
                // regenerate instead of reporting the missing file
                $this->reset();
            }
        }

        return null;
    }

    /**
     * whether the file still exists on the storage after a failed read,
     * treating an indeterminate result as existing (storage-side problem)
     */
    private function existsOnStorageAfterFailedRead(FilesystemOperator $storage, string $storagePath): bool
    {
        try {
            return $storage->fileExists($storagePath);
        } catch (FilesystemException) {
            return true;
        }
    }

    /**
     * @internal
     */
    protected function getThumbnailStorage(): FilesystemOperator
    {
        return Storage::get('thumbnail');
    }

    /**
     * The asset owning the thumbnail status cache entries for the current path reference.
     * This can differ from the thumbnail's own asset when the path reference is delegated
     * to another asset's thumbnail, e.g. custom video poster images.
     *
     * @internal
     */
    protected function getThumbnailStatusCacheOwner(): ?Asset
    {
        return $this->asset;
    }

    public function getPathReference(bool $deferredAllowed = false): array
    {
        if (!$deferredAllowed && (($this->pathReference['type'] ?? '') === 'deferred')) {
            $this->pathReference = [];
        }

        if (empty($this->pathReference)
            && $this->asset instanceof Image
            && $this->config?->usesOriginalSvgOutput($this->asset)) {
            $this->pathReference = [
                'src' => $this->asset->getRealFullPath(),
                'type' => 'asset',
            ];
        }

        if (empty($this->pathReference)) {
            $this->generate($deferredAllowed);
        }

        return $this->pathReference;
    }

    /**
     * @internal
     */
    public function reset(): void
    {
        $this->pathReference = [];
        $this->width = null;
        $this->height = null;
        $this->realHeight = null;
        $this->realWidth = null;
    }

    public function getWidth(): ?int
    {
        if (!$this->width) {
            $this->getDimensions();
        }

        return $this->width;
    }

    public function getHeight(): ?int
    {
        if (!$this->height) {
            $this->getDimensions();
        }

        return $this->height;
    }

    public function getRealWidth(): ?int
    {
        if (!$this->realWidth) {
            $this->getDimensions();
        }

        return $this->realWidth;
    }

    public function getRealHeight(): ?int
    {
        if (!$this->realHeight) {
            $this->getDimensions();
        }

        return $this->realHeight;
    }

    /**
     * @internal
     *
     * @return array{width?: int, height?: int}
     */
    public function readDimensionsFromFile(): array
    {
        $dimensions = [];
        $pathReference = $this->getPathReference();
        if (in_array($pathReference['type'], ['thumbnail', 'asset'])) {
            try {
                $localFile = $this->getLocalFile();
                $asset = $this->asset;
                if (null !== $localFile && $pathReference['type'] === 'asset' && $asset instanceof Image) {
                    $dimensions = $asset->getDimensionsFromFile($localFile) ?? [];

                    // Pass-through output still exposes the configuration's logical dimensions.
                    // Reapply the zero-I/O plan to the dimensions discovered by this single physical read.
                    $config = $this->getConfig();
                    if (isset($dimensions['width'], $dimensions['height'])
                        && $config
                        && ($config->usesOriginalSvgOutput($asset)
                            || Processor::usesOriginalAssetOutput($asset, $config))) {
                        $estimatedDimensions = $config->getEstimatedDimensionsForSource(
                            $asset,
                            $dimensions['width'],
                            $dimensions['height']
                        );
                        if (isset($estimatedDimensions['width'], $estimatedDimensions['height'])
                            && $estimatedDimensions['width'] > 0
                            && $estimatedDimensions['height'] > 0) {
                            $dimensions = $estimatedDimensions;
                        }
                    }
                } elseif (null !== $localFile && $asset !== null && isset($pathReference['storagePath']) && $config = $this->getConfig()) {
                    $filename = basename($pathReference['storagePath']);
                    $asset->addThumbnailFileToCache(
                        $localFile,
                        $filename,
                        $config
                    );
                    $thumbnail = $asset->getDao()->getCachedThumbnail($config->getName(), $filename);
                    if (isset($thumbnail['width'], $thumbnail['height'])) {
                        $dimensions['width'] = $thumbnail['width'];
                        $dimensions['height'] = $thumbnail['height'];
                    }
                }
            } catch (Exception $e) {
                // noting to do
            }
        }

        return $dimensions;
    }

    /**
     * @return array{width: ?int, height: ?int}
     */
    public function getDimensions(): array
    {
        if (!$this->width || !$this->height) {
            $config = $this->getConfig();
            // read the property: thumbnails of videos/documents may have no asset, getAsset() is non-nullable
            $asset = $this->asset;
            $dimensions = [];

            if ($config && $asset !== null) {
                $statusCacheEnabled = PimcoreConfig::getSystemConfiguration('assets')['image']['thumbnails']['status_cache'];
                if ($statusCacheEnabled) {
                    $thumbnail = $asset->getDao()->getCachedThumbnail($config->getName(), $this->getFilename());
                    if (isset($thumbnail['width'], $thumbnail['height'])) {
                        $dimensions['width'] = $thumbnail['width'];
                        $dimensions['height'] = $thumbnail['height'];
                    }
                }
            }

            // try to calculate the final dimensions based on the thumbnail configuration
            if (empty($dimensions) && $config && $asset instanceof Image) {
                $estimatedDimensions = $config->getEstimatedDimensions($asset);
                if (isset($estimatedDimensions['width'], $estimatedDimensions['height'])
                    && $estimatedDimensions['width'] > 0
                    && $estimatedDimensions['height'] > 0) {
                    $dimensions = $estimatedDimensions;
                }
            }

            if (empty($dimensions)) {
                // unable to calculate dimensions -> use fallback
                // generate the thumbnail and get dimensions from the thumbnail file
                $dimensions = $this->readDimensionsFromFile();
            }

            // realWidth / realHeight is only relevant if using high-res option (retina, ...)
            $width = $dimensions['width'] ?? null;
            $this->width = $this->realWidth = ($width !== null ? (int) $width : null);
            $height = $dimensions['height'] ?? null;
            $this->height = $this->realHeight = ($height !== null ? (int) $height : null);
            if ($config && $config->getHighResolution() > 1) {
                if ($this->width) {
                    $this->width = (int)floor($this->realWidth / $config->getHighResolution());
                }
                if ($this->height) {
                    $this->height = (int)floor($this->realHeight / $config->getHighResolution());
                }
            }
        }

        return [
            'width' => $this->width,
            'height' => $this->height,
        ];
    }

    public function getAsset(): Asset
    {
        return $this->asset;
    }

    public function getConfig(): ?Config
    {
        return $this->config;
    }

    public function getMimeType(): string
    {
        if (!$this->mimetype) {
            $pathReference = $this->getPathReference(true);
            if ($pathReference['type'] === 'data-uri') {
                $this->mimetype = substr($pathReference['src'], 5, strpos($pathReference['src'], ';') - 5);
            } else {
                $fileExt = $this->getFileExtension();
                $mimeTypes = MimeTypes::getDefault()->getMimeTypes($fileExt);

                if (!empty($mimeTypes)) {
                    $this->mimetype = $mimeTypes[0];
                } else {
                    // unknown
                    $this->mimetype = 'application/octet-stream';
                }
            }
        }

        return $this->mimetype;
    }

    public function getFileExtension(): string
    {
        return pathinfo($this->getPath(), PATHINFO_EXTENSION);
    }

    /**
     * Path reference used whenever no thumbnail can be provided at all, so that the path getters
     * always resolve to a valid (placeholder) path instead of null.
     *
     * @internal
     *
     * @return array{type: string, src: string}
     */
    protected function getErrorPathReference(): array
    {
        return [
            'type' => 'error',
            'src' => '/bundles/pimcorecore/img/filetype-not-supported.svg',
        ];
    }

    protected function convertToWebPath(array $pathReference, bool $frontend): ?string
    {
        $type = $pathReference['type'] ?? null;
        $path = $pathReference['src'] ?? null;

        if ($path === null) {
            // an incomplete path reference must not result in a null path, as the path getters are
            // contracted to return a string - use the placeholder instead
            $pathReference = $this->getErrorPathReference();
            $type = $pathReference['type'];
            $path = $pathReference['src'];
        }

        if ($frontend) {
            if ($type === 'data-uri') {
                return $path;
            } elseif ($type === 'deferred') {
                $prefix = \Pimcore\Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail_deferred'];
                $path = $prefix . urlencode_ignore_slash($path);
            } elseif ($type === 'thumbnail') {
                $prefix = \Pimcore\Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail'];
                $path = $prefix . urlencode_ignore_slash($path);
            } elseif ($type === 'asset') {
                $prefix = \Pimcore\Config::getSystemConfiguration('assets')['frontend_prefixes']['source'];
                if ($prefix !== '' && $prefix !== null) {
                    // a prefix pointing straight at the storage (CDN/bucket) needs the pre-move physical
                    // path while a queued folder move is pending; a prefix served through Pimcore keeps
                    // the logical path (storage_operation_queue.resolve_frontend_paths: false)
                    $path = Pimcore::getContainer()->get(\Pimcore\Asset\StorageQueue\FrontendPathResolver::class)
                        ->resolvePhysicalPath($path, $this->asset?->getModificationDate());
                }
                $path = $prefix . urlencode_ignore_slash($path);
            } else {
                $path = urlencode_ignore_slash($path);
            }
        }

        return $path;
    }

    public function getFrontendPath(): string
    {
        $path = $this->getPath(['deferredAllowed' => true, 'frontend' => true]);
        if (!preg_match('@^(https?|data):@', $path)) {
            $path = \Pimcore\Tool::getHostUrl() . $path;
        }

        return $path;
    }

    /**
     * @internal
     *
     * @throws Exception
     */
    public function getLocalFile(): ?string
    {
        $stream = $this->getStream();

        if (null === $stream) {
            return null;
        }

        if (is_resource($stream)) {
            $pathReference = $this->getPathReference();
            $sourcePath = (string) ($pathReference['storagePath'] ?? $pathReference['src'] ?? '');
            $sourcePath = (string) (parse_url($sourcePath, PHP_URL_PATH) ?: $sourcePath);
            $fileExtension = pathinfo($sourcePath, PATHINFO_EXTENSION);
            if ($fileExtension === '' && $this->asset instanceof Image) {
                $fileExtension = pathinfo($this->asset->getFilename(), PATHINFO_EXTENSION);
            }

            $metadata = stream_get_meta_data($stream);
            $streamUri = $metadata['uri'] ?? null;
            if (is_string($streamUri) && stream_is_local($stream) && is_file($streamUri)) {
                $streamPath = (string) (parse_url($streamUri, PHP_URL_PATH) ?: $streamUri);
                $streamExtension = pathinfo($streamPath, PATHINFO_EXTENSION);
                if ($fileExtension !== '' && strcasecmp($streamExtension, $fileExtension) === 0) {
                    fclose($stream);

                    return $streamUri;
                }
            }

            $localFile = File::getLocalTempFilePath($fileExtension ?: null);
            $destination = fopen($localFile, 'wb', false, File::getContext());
            if ($destination === false) {
                fclose($stream);

                throw new Exception(sprintf('Unable to create temporary file in %s', $localFile));
            }

            try {
                if ($metadata['seekable'] && !rewind($stream)) {
                    throw new Exception('Unable to rewind thumbnail stream before copying');
                }
                if (stream_copy_to_stream($stream, $destination) === false) {
                    throw new Exception(sprintf('Unable to copy thumbnail stream to %s', $localFile));
                }
            } finally {
                fclose($destination);
                fclose($stream);
            }

            return $localFile;
        }

        return null;
    }

    public function exists(): bool
    {
        $pathReference = $this->getPathReference(true);
        $type = $pathReference['type'] ?? '';
        if (
            $type === 'asset' ||
            $type === 'data-uri' ||
            $type === 'thumbnail'
        ) {
            return true;
        } elseif ($type === 'deferred') {
            return false;
        } elseif (isset($pathReference['storagePath'])) {
            // this is probably redundant, but as it doesn't hurt we can keep it
            return $this->existsOnStorage($pathReference);
        }

        return false;
    }

    /**
     * @internal
     *
     * @throws \League\Flysystem\FilesystemException
     */
    public function existsOnStorage(?array $pathReference = []): bool
    {
        $pathReference ??= $this->getPathReference(true);
        if (isset($pathReference['storagePath'])) {
            // this is probably redundant, but as it doesn't hurt we can keep it
            return Storage::get('thumbnail')->fileExists($pathReference['storagePath']);
        }

        return false;
    }

    public static function supportsFormat(string $format): bool
    {
        if (!isset(self::$supportedFormats[$format])) {
            self::$supportedFormats[$format] = \Pimcore\Image::getInstance()->supportsFormat($format);
        }

        return self::$supportedFormats[$format];
    }

    public function getFileSize(): ?int
    {
        $statusCacheEnabled = PimcoreConfig::getSystemConfiguration('assets')['image']['thumbnails']['status_cache'];
        $config = $this->getConfig();
        if ($statusCacheEnabled && $this->asset !== null && $config !== null) {
            $thumbnail = $this->asset->getDao()->getCachedThumbnail($config->getName(), $this->getFilename());
            if ($thumbnail && $thumbnail['filesize']) {
                return $thumbnail['filesize'];
            }
        }

        $pathReference = $this->getPathReference(false);
        if ($pathReference['type'] === 'asset') {
            return $this->asset->getFileSize();
        } elseif (isset($pathReference['storagePath'])) {
            return Tool\Storage::get('thumbnail')->fileSize($pathReference['storagePath']);
        }

        return null;
    }

    /**
     * @internal
     */
    public function getFilename(): string
    {
        $pathReference = $this->getPathReference(true);

        return basename($pathReference['src']);
    }

    /**
     * Returns path for thumbnail image in a given file format
     *
     *
     */
    public function getAsFormat(string $format): static
    {
        $thumb = clone $this;

        $config = $thumb->getConfig() ? clone $thumb->getConfig() : new Config();
        $config->setFormat($format);

        $thumb->config = $config;
        $thumb->reset();

        return $thumb;
    }

    private function checkAllowedFormats(string $format, ?Asset $asset = null): bool
    {
        $format = strtolower($format);
        if ($asset) {
            if ($format === 'original' || Config::isAutoFormat($format)) {
                return true;
            }

            $original = strtolower(pathinfo($asset->getRealFullPath(), PATHINFO_EXTENSION));

            if ($format === $original) {
                return true;
            }
        }

        $assetConfig = PimcoreConfig::getSystemConfiguration('assets');

        return in_array(
            $format,
            $assetConfig['thumbnails']['allowed_formats'],
            true
        );
    }

    private function checkMaxScalingFactor(?float $scalingFactor = null): bool
    {
        if ($scalingFactor === null) {
            return true;
        }

        $assetConfig = PimcoreConfig::getSystemConfiguration('assets');

        return $scalingFactor <= $assetConfig['thumbnails']['max_scaling_factor'];
    }
}
