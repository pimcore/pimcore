<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Model;

use Error;
use Exception;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use Normalizer;
use Pimcore;
use Pimcore\Asset\StorageQueue\FrontendPathResolver;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Config;
use Pimcore\Db;
use Pimcore\Event\AssetEvents;
use Pimcore\Event\FrontendEvents;
use Pimcore\Event\Model\Asset\ResolveMimeTypeEvent;
use Pimcore\Event\Model\AssetEvent;
use Pimcore\File;
use Pimcore\Helper\MimeTypeHelper;
use Pimcore\Helper\TemporaryFileHelperTrait;
use Pimcore\Loader\ImplementationLoader\Exception\UnsupportedException;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Logger;
use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Messenger\VersionDeleteMessage;
use Pimcore\Model\Asset\Dao;
use Pimcore\Model\Asset\Folder;
use Pimcore\Model\Asset\Image\Thumbnail\Config as ThumbnailConfig;
use Pimcore\Model\Asset\Image\Thumbnail\PreGenerationDispatcher;
use Pimcore\Model\Asset\Listing;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\Data;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\DataDefinitionInterface;
use Pimcore\Model\Element\DuplicateFullPathException;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\Traits\ScheduledTasksTrait;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Model\Exception\NotFoundException;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tool;
use Pimcore\Tool\Serialize;
use Pimcore\Tool\Storage;
use RuntimeException;
use stdClass;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;
use TypeError;

/**
 * @method Dao getDao()
 * @method bool __isBasedOnLatestData()
 * @method int getChildAmount($user = null)
 * @method string|null getCurrentFullPath()
 * @method Version|null getLatestVersion(?int $userId = null, bool $includingPublished = false)
 */
class Asset extends Element\AbstractElement
{
    use ScheduledTasksTrait;
    use TemporaryFileHelperTrait;

    public const CUSTOM_SETTING_PROCESSING_FAILED = 'pimcore-asset-processing-failed';

    /**
     * Marks an asset that was added without a version (see `pimcore.assets.versions.skip_initial_version`), so that
     * its persisted state is versioned before its first modification even if the option is disabled in the meantime
     */
    private const CUSTOM_SETTING_INITIAL_VERSION_SKIPPED = 'pimcore-asset-initial-version-skipped';

    /**
     * @internal
     *
     */
    protected string $type = '';

    /**
     * @internal
     *
     */
    protected ?string $filename = null;

    /**
     * @internal
     *
     */
    protected ?string $mimetype = null;

    /**
     * @internal
     *
     * @var resource|null
     */
    protected $stream;

    private bool $streamIsPlaceholder = false;

    /**
     * @internal
     *
     */
    protected ?array $versions = null;

    /**
     * @internal
     *
     */
    protected array $metadata = [];

    /**
     * List of some custom settings  [key] => value
     * Here there can be stored some data, eg. the video thumbnail files, ...  of the asset, ...
     *
     * @internal
     *
     */
    protected array $customSettings = [];

    /**
     * @internal
     *
     * @var bool whether custom settings should go into the cache or not -> depending on the size of the data stored there
     */
    protected bool $customSettingsCanBeCached = true;

    /**
     * @internal
     */
    protected bool $customSettingsNeedRefresh = false;

    /**
     * @internal
     *
     */
    protected bool $hasMetaData = false;

    /**
     * @internal
     *
     */
    protected ?Listing $siblings = null;

    /**
     * @internal
     *
     */
    protected bool $dataChanged = false;

    /**
     * @internal
     */
    protected ?int $dataModificationDate = null;

    public function getDataModificationDate(): ?int
    {
        return $this->dataModificationDate;
    }

    /**
     * @return $this
     */
    public function setDataModificationDate(?int $dataModificationDate): static
    {
        $this->dataModificationDate = $dataModificationDate;

        return $this;
    }

    protected function getBlockedVars(): array
    {
        $blockedVars = ['scheduledTasks', 'versions', 'stream', 'streamIsPlaceholder'];

        if (!$this->isInDumpState()) {
            // for caching asset
            $blockedVars = array_merge($blockedVars, ['children', 'properties']);

            if ($this->customSettingsCanBeCached === false) {
                $blockedVars[] = 'customSettings';
            }
        }

        return $blockedVars;
    }

    public function __sleep(): array
    {
        $blockedVars = parent::__sleep();
        if (in_array('customSettings', $blockedVars)) {
            $this->customSettingsNeedRefresh = true;
        }

        return $blockedVars;
    }

    public static function getTypes(): array
    {
        $assetsConfig = Config::getSystemConfiguration('assets');
        if (isset($assetsConfig['type_definitions']['map']) && is_array($assetsConfig['type_definitions']['map'])) {
            return array_keys($assetsConfig['type_definitions']['map']);
        }

        return [];
    }

    /**
     * Static helper to get an asset by the passed path
     *
     *
     */
    public static function getByPath(string $path, array $params = []): static|null
    {
        if (!$path) {
            return null;
        }

        $path = Element\Service::correctPath($path);

        try {
            $asset = new static();

            Element\Service::getByPathWithNfcFallback(
                fn (string $candidate) => $asset->getDao()->getByPath($candidate),
                $path
            );

            return static::getById(
                $asset->getId(),
                Service::prepareGetByIdParams($params)
            );
        } catch (NotFoundException $e) {
            return null;
        }
    }

    /**
     * @internal
     *
     *
     */
    protected static function typeMatch(Asset $asset): bool
    {
        $staticType = static::class;
        if ($staticType !== Asset::class) {
            if (!$asset instanceof $staticType) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{force?: bool, ...} $params
     */
    public static function getById(int $id, array $params = []): ?static
    {
        if ($id < 1) {
            return null;
        }

        $cacheKey = self::getCacheKey($id);

        $params = Service::prepareGetByIdParams($params);

        if (!$params['force'] && RuntimeCache::isRegistered($cacheKey)) {
            $asset = RuntimeCache::get($cacheKey);
            if ($asset && static::typeMatch($asset)) {
                return $asset;
            }
        }

        if ($params['force'] || !($asset = Cache::load($cacheKey))) {
            $asset = new static();

            try {
                $asset->getDao()->getById($id);

                $className = Pimcore::getContainer()->get('pimcore.class.resolver.asset')->resolve($asset->getType());
                /** @var Asset $newAsset */
                $newAsset = self::getModelFactory()->build($className);

                if (get_class($asset) !== get_class($newAsset)) {
                    $asset = $newAsset;
                    $asset->getDao()->getById($id);
                }

                RuntimeCache::set($cacheKey, $asset);
                if ($asset->getModificationDate() !== null) {
                    $asset->__setDataVersionTimestamp($asset->getModificationDate());
                }

                $asset->resetDirtyMap();

                Cache::save($asset, $cacheKey);
            } catch (NotFoundException|UnsupportedException $e) {
                $asset = null;
            }
        } else {
            RuntimeCache::set($cacheKey, $asset);
        }

        if ($asset && static::typeMatch($asset)) {
            Pimcore::getEventDispatcher()->dispatch(
                new AssetEvent($asset, ['params' => $params]),
                AssetEvents::POST_LOAD
            );
        } else {
            $asset = null;
        }

        return $asset;
    }

    public static function create(int $parentId, array $data = [], bool $save = true): Asset
    {
        // create already the real class for the asset type, this is especially for images, because a system-thumbnail
        // (tree) is generated immediately after creating an image
        $type = 'unknown';
        $tmpFile = null;

        try {
            if (
                array_key_exists('filename', $data) &&
                (
                    array_key_exists('data', $data) ||
                    array_key_exists('sourcePath', $data) ||
                    array_key_exists('stream', $data)
                )
            ) {
                $mimeTypeHelper = new MimeTypeHelper();
                $mimeType = 'directory';
                $mimeTypeGuessData = null;
                if (array_key_exists('data', $data) || array_key_exists('stream', $data)) {
                    $tmpFile = PIMCORE_SYSTEM_TEMP_DIRECTORY . '/asset-create-tmp-file-' . uniqid() . '.' . pathinfo($data['filename'], PATHINFO_EXTENSION);
                    $mimeTypeGuessData = $tmpFile;

                    if (!str_starts_with($tmpFile, PIMCORE_SYSTEM_TEMP_DIRECTORY)) {
                        throw new InvalidArgumentException('Invalid filename');
                    }

                    if (array_key_exists('data', $data)) {
                        $filesystem = new Filesystem();
                        $filesystem->dumpFile($tmpFile, $data['data']);
                    } else {
                        // guess mime type from stream directly
                        $mimeTypeGuessData = $data['stream'];
                    }

                    $mimeType = $mimeTypeHelper->guessMimeType(
                        $mimeTypeGuessData
                    );
                } else {
                    if (!is_dir($data['sourcePath'])) {
                        $mimeTypeGuessData = $data['sourcePath'];
                        if (is_file($data['sourcePath'])) {
                            $data['stream'] = fopen($data['sourcePath'], 'rb', false, File::getContext());
                        }
                        $mimeType = $mimeTypeHelper->guessMimeType($mimeTypeGuessData);
                    }
                    unset($data['sourcePath']);
                }

                $mimeType ??= 'application/octet-stream';
                $mimeType = self::resolveMimeTypeFromMapping($mimeType, $data['filename']);
                $mimeTypeEvent = new ResolveMimeTypeEvent($data['filename'], $mimeType);
                Pimcore::getEventDispatcher()->dispatch($mimeTypeEvent, AssetEvents::RESOLVE_MIME_TYPE);
                $mimeType = $mimeTypeEvent->getMimeType();

                $type = self::getTypeFromMimeMapping($mimeType, $data['filename']);
                // only check maxpixels if it is an image
                if ($type === 'image' && $mimeTypeGuessData) {
                    self::checkMaxPixels($mimeTypeGuessData, $data);
                }

                if (array_key_exists('type', $data)) {
                    unset($data['type']);
                }
            } elseif (array_key_exists('type', $data)) {
                $type = $data['type'];
                unset($data['type']);
            }

            $className = Pimcore::getContainer()->get('pimcore.class.resolver.asset')->resolve($type)
                ?? throw new InvalidArgumentException('Invalid asset type provided');

            /** @var Asset $asset */
            $asset = self::getModelFactory()->build($className);
            $asset->setParentId($parentId);
            self::checkCreateData($data);
            $asset->setValues($data);

            if ($save) {
                $asset->save();
            }

            return $asset;
        } finally {
            // remove the mime-detection temp file on every exit path - a throwing
            // validation, type resolution or save previously leaked one per failed create
            if ($tmpFile !== null && file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    private static function getImageSizeFromStream(mixed $stream): array
    {
        if (!is_resource($stream)) {
            return [];
        }
        $size = getimagesizefromstring(
            @stream_get_contents($stream)
        );

        return $size === false ? [] : $size;
    }

    private static function checkMaxPixels(mixed $localPathOrStream, array $data): void
    {
        // this check is intentionally done in Asset::create() because in Asset::update() it would result
        // in an additional download from remote storage if configured, so in terms of performance
        // this is the more efficient way
        $maxPixels = (int)Config::getSystemConfiguration('assets')['image']['max_pixels'];
        if (is_string($localPathOrStream)) {
            $size = @getimagesize($localPathOrStream);
        } else {
            $size = self::getImageSizeFromStream($localPathOrStream);
        }
        if ($maxPixels && $size) {
            $imagePixels = ($size[0] * $size[1]);
            if ($imagePixels > $maxPixels) {
                Logger::error("Image to be created {$localPathOrStream} (temp. path) exceeds max pixel size of {$maxPixels}, you can change the value in config pimcore.assets.image.max_pixels");

                $diff = sqrt(1 + $imagePixels / $maxPixels);
                $suggestion_0 = (int)round($size[0] / $diff, -2, PHP_ROUND_HALF_DOWN);
                $suggestion_1 = (int)round($size[1] / $diff, -2, PHP_ROUND_HALF_DOWN);

                $mp = $maxPixels / 1_000_000;

                throw (new StructuredValidationException(
                    "<p>Image dimensions of <em>{$data['filename']}</em> are too large.</p>
<p>Max size: <code>{$mp}</code> <abbr title='Million pixels'>Megapixels</abbr></p>
<p>Suggestion: resize to <code>{$suggestion_0}&times;{$suggestion_1}</code> pixels or smaller.</p>"))
                    ->setTranslation(
                        ValidationMessageKey::IMAGE_TOO_LARGE,
                        [
                            'filename' => $data['filename'],
                            'max_megapixels' => $mp,
                            'suggested_width' => $suggestion_0,
                            'suggested_height' => $suggestion_1,
                        ],
                    );
            }
        }
    }

    /**
     *
     *
     * @throws Exception
     */
    public static function getList(array $config = []): Listing
    {
        $listClass = Listing::class;

        /** @var Listing $list */
        $list = self::getModelFactory()->build($listClass);
        $list->setValues($config);

        return $list;
    }

    /**
     *
     *
     * @internal
     */
    public static function resolveMimeTypeFromMapping(string $detectedMimeType, string $filename): string
    {
        if ($detectedMimeType === 'directory') {
            return $detectedMimeType;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($extension === '') {
            return $detectedMimeType;
        }

        $mappings = Config::getSystemConfiguration('assets')['mime_mappings'] ?? [];
        if (isset($mappings[$extension])) {
            return (string)$mappings[$extension];
        }

        return $detectedMimeType;
    }

    /**
     *
     *
     * @internal
     */
    public static function getTypeFromMimeMapping(string $mimeType, string $filename): string
    {
        if ($mimeType == 'directory') {
            return 'folder';
        }

        $type = null;
        $assetTypes = Config::getSystemConfiguration('assets')['type_definitions']['map'];

        foreach ($assetTypes as $assetType => $assetTypeConfiguration) {
            foreach ($assetTypeConfiguration['matching'] as $pattern) {
                if (preg_match($pattern, $mimeType . ' .' . pathinfo($filename, PATHINFO_EXTENSION))) {
                    $type = $assetType;

                    break;
                }
            }

            // break at first match
            if ($type) {
                break;
            }
        }

        if (!$type) {
            $type = 'unknown';
        }

        return $type;
    }

    public function save(array $parameters = []): static
    {
        $isUpdate = false;
        $differentOldPath = null;
        $updatedChildren = [];
        // the paths are set as long as files can be at the new path, but the new path is not committed yet
        /** @var string|null $movedFrom assigned by reference in the closures below */
        $movedFrom = null;
        /** @var string|null $movedTo assigned by reference in the closures below */
        $movedTo = null;

        $this->retryableTransaction(
            beforeRetryables: function () use (&$parameters, &$isUpdate) {
                $preEvent = new AssetEvent($this, $parameters);

                if ($this->getId()) {
                    $isUpdate = true;
                    $this->dispatchEvent($preEvent, AssetEvents::PRE_UPDATE);
                } else {
                    $this->dispatchEvent($preEvent, AssetEvents::PRE_ADD);
                }

                $parameters = $preEvent->getArguments();

                $this->assertExistingVersionCanBeWritten($parameters);

                $this->correctPath();

                // need for $this->update() for certain types (image, video, document)
                $parameters['isUpdate'] = $isUpdate;

                if ($this->getType() != 'folder') {
                    if (!$isUpdate) {
                        // remember that no version is created for the upload (see `pimcore.assets.versions.skip_initial_version`)
                        if (self::isInitialVersionSkipped()) {
                            $this->setCustomSetting(self::CUSTOM_SETTING_INITIAL_VERSION_SKIPPED, true);
                        } else {
                            $this->removeCustomSetting(self::CUSTOM_SETTING_INITIAL_VERSION_SKIPPED);
                        }
                    } elseif ($this->isVersionOfPersistedStatePending()) {
                        // if no version was created when the asset was added, version the persisted state before it
                        // gets overwritten by the first modification, so that the original state of the asset stays
                        // restorable. This is committed before the save transaction on purpose: the asset storage isn't
                        // transactional, so a failing save may already have overwritten the binary data and the
                        // snapshot must be kept as the only copy of it
                        $this->saveVersionOfPersistedStateInTransaction();
                    }
                }
            },
            retryableFunc: function () use (&$parameters, &$isUpdate, &$differentOldPath, &$updatedChildren, &$movedFrom, &$movedTo) {
                if (!$isUpdate) {
                    $this->getDao()->create();
                }

                // get the old path from the database before the update is done
                $oldPath = null;
                if ($isUpdate) {
                    $oldPath = $this->getDao()->getCurrentFullPath();
                }

                $this->update($parameters);

                $storage = Storage::get('asset');
                // if the old path is different from the new path, update all children
                $updatedChildren = [];
                if ($oldPath && $oldPath != $this->getRealFullPath()) {
                    $differentOldPath = $oldPath;

                    // First make DB updates:
                    $this->getDao()->updateWorkspaces();
                    $updatedChildren = $this->getDao()->updateChildPaths($oldPath);

                    // then update thumbnails
                    // TODO: determine if failure on moving thumbnails should be ignored
                    $this->relocateThumbnails($oldPath);

                    // finally move the actual assets themselves
                    // We do this last so that any prior errors don't require a rollback
                    // on potentially a remote service.
                    // The paths are remembered before, as the storage can also fail after it has moved the files.
                    $movedFrom = $oldPath;
                    $movedTo = $this->getRealFullPath();
                    $this->moveDirectoryOnStorage($storage, $oldPath);
                }

                // lastly create a new version if necessary
                // this has to be after the registry update and the DB update, otherwise this would cause problem in the
                // $this->__wakeUp() method which is called by $version->save(); (path correction for version restore)
                if ($this->getType() != 'folder') {
                    // optionally no version is created when adding an asset (see `pimcore.assets.versions.skip_initial_version`),
                    // an asset which is modified already got a version of its persisted state before this transaction
                    /** @var bool $isUpdate assigned by reference in beforeRetryables */
                    if ($isUpdate || !self::isInitialVersionSkipped()) {
                        // only `existingVersion` is passed on, the versioning events keep their arguments
                        $this->saveVersion(false, false, $parameters['versionNote'] ?? null, array_intersect_key($parameters, ['existingVersion' => true]));
                    } else {
                        // scheduled tasks are saved always, they are not versioned (see saveVersion())
                        $this->saveScheduledTasks();
                    }
                    $this->closeStream(); // set stream to null, so that the source stream isn't used anymore after saving
                }
            },
            onCommit: function () use (&$parameters, &$isUpdate, &$differentOldPath, &$updatedChildren, &$movedFrom, &$movedTo) {
                // the new path is persisted, so a failure from here on must not move the files back
                $movedFrom = $movedTo = null;

                $additionalTags = [];

                foreach ($updatedChildren as $assetId) {
                    $tag = 'asset_' . $assetId;
                    $additionalTags[] = $tag;

                    // remove the child also from registry (internal cache) to avoid path inconsistencies during long running scripts, such as CLI
                    RuntimeCache::set($tag, null);
                }

                $this->clearDependentCache($additionalTags);

                if ($differentOldPath) {
                    $this->renewInheritedProperties();
                }

                // add to queue that saves dependencies
                $this->addToDependenciesQueue();

                if ($this->getDataChanged()) {
                    $this->removeCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED);
                    if (in_array($this->getType(), ['image', 'video', 'document'])) {
                        $this->addToUpdateTaskQueue();
                    }

                    // not left to the update task: that one is not queued while another task of this
                    // asset is pending, and it is re-queued for unchanged binaries as well
                    if ($this instanceof Asset\Image) {
                        Pimcore::getContainer()->get(PreGenerationDispatcher::class)->dispatch($this);
                    }
                }

                $this->setDataChanged(false);

                $postEvent = new AssetEvent($this, $parameters);
                if ($isUpdate) {
                    if ($differentOldPath) {
                        $postEvent->setArgument('oldPath', $differentOldPath);
                    }
                    $this->dispatchEvent($postEvent, AssetEvents::POST_UPDATE);
                } else {
                    $this->dispatchEvent($postEvent, AssetEvents::POST_ADD);
                }
            },
            onBeforeRetry: function (Throwable $e) use (&$movedFrom, &$movedTo) {
                // Errors are neither retried nor passed to onFailure. Nothing is moved back before a retry: it finds
                // the files at the new path, and reads new binary data from there
                if ($e instanceof Error && $movedFrom !== null && $movedTo !== null) {
                    $this->undoMoveOnStorage($movedTo, $movedFrom);
                }
            },
            onFailure: function ($e) use (&$parameters, &$isUpdate, &$movedFrom, &$movedTo) {
                if ($movedFrom !== null && $movedTo !== null) {
                    $this->undoMoveOnStorage($movedTo, $movedFrom);
                }

                $failureEvent = new AssetEvent($this, $parameters);
                $failureEvent->setArgument('exception', $e);
                if ($isUpdate) {
                    $this->dispatchEvent($failureEvent, AssetEvents::POST_UPDATE_FAILURE);
                } else {
                    $this->dispatchEvent($failureEvent, AssetEvents::POST_ADD_FAILURE);
                }
            }
        );

        return $this;
    }

    /**
     * @internal
     *
     * @throws Exception|DuplicateFullPathException
     */
    public function correctPath(): void
    {
        // set path
        if ($this->getId() != 1) { // not for the root node
            if (!Element\Service::isValidKey($this->getKey(), 'asset')) {
                throw new Exception("invalid filename '" . $this->getKey() . "' for asset with id [ " . $this->getId() . ' ]');
            }

            if (!$this->getParentId()) {
                throw new Exception('ParentID is mandatory and can´t be null. If you want to add the element as a child to the tree´s root node, consider setting ParentID to 1.');
            }

            if ($this->getParentId() == $this->getId()) {
                throw new Exception("ParentID and ID are identical, an element can't be the parent of itself in the tree.");
            }

            if ($this->getFilename() === '..' || $this->getFilename() === '.') {
                throw new Exception('Cannot create asset called ".." or "."');
            }

            $parent = Asset::getById($this->getParentId());
            if (!$parent) {
                throw new Exception('ParentID not found.');
            }

            // use the parent's path from the database here (getCurrentFullPath),
            //to ensure the path really exists and does not rely on the path
            // that is currently in the parent asset (in memory),
            //because this might have changed but wasn't not saved
            $this->setPath(str_replace('//', '/', $parent->getCurrentFullPath() . '/'));
        } elseif ($this->getId() == 1) {
            // some data in root node should always be the same
            $this->setParentId(0);
            $this->setPath('/');
            $this->setFilename('');
            $this->setType('folder');
        }

        // do not allow PHP and .htaccess files
        if (preg_match('@\.ph(p(\d+(\.\d+)*)?|t(ml)?|ps|ar)$@i', $this->getFilename()) || $this->getFilename() == '.htaccess') {
            $this->setFilename($this->getFilename() . '.txt');
        }

        // also block extensions that would be served with an executable/active content-type and
        // can be used for stored XSS (e.g. via WebDAV uploads), but only when the filename
        // itself is being set for the first time or changed (create or rename). Moving an asset
        // to a different folder alone does not change its filename and is therefore not
        // affected by this check. This is intentionally not applied when an existing asset is
        // saved without its filename changing, since that would silently rename (and break
        // every reference to) any already-stored .html/.js asset the next time it is saved for
        // an unrelated reason (e.g. a metadata edit) - but a rename must still be checked,
        // otherwise an asset could bypass the denylist by being uploaded under a harmless name
        // and renamed to a dangerous one afterwards. The DB lookup needed to detect a rename is
        // only done once the extension itself is already dangerous, so a normal save (.jpg,
        // .pdf, ...) never pays for it.
        if (preg_match('@\.(html?|xht(ml)?|shtml|js|mjs)$@i', $this->getFilename())) {
            $storedFilename = $this->getId() ? basename((string) $this->getCurrentFullPath()) : null;
            if ($storedFilename !== $this->getFilename()) {
                $this->setFilename($this->getFilename() . '.txt');
            }
        }

        if (mb_strlen($this->getFilename()) > 255) {
            throw new Exception('Filenames longer than 255 characters are not allowed');
        }

        if (Asset\Service::pathExists($this->getRealFullPath())) {
            $duplicate = Asset::getByPath($this->getRealFullPath());
            if ($duplicate instanceof Asset && $duplicate->getId() != $this->getId()) {
                $duplicateFullPathException = new DuplicateFullPathException('Duplicate full path [ ' . $this->getRealFullPath() . ' ] - cannot save asset');
                $duplicateFullPathException->setDuplicateElement($duplicate);
                $duplicateFullPathException->setCauseElement($this);

                throw $duplicateFullPathException;
            }
        }

        $this->validatePathLength();
    }

    /**
     * @param array $params additional parameters (e.g. "versionNote" for the version note)
     *
     * @throws Exception
     *
     * @internal
     */
    protected function update(array $params = []): void
    {
        $storage = Storage::get('asset');

        $this->updateModificationInfos();

        $path = $this->getRealFullPath();
        $typeChanged = false;

        if ($this->getType() != 'folder') {
            if ($this->getDataChanged()) {
                $src = $this->getStream();

                $existingStream = $storage->fileExists($path) ? $storage->readStream($path) : null;
                if (!$existingStream || !stream_is_local($existingStream)) {
                    // write stream directly if target file doesn't exist or if target is a remote storage
                    // this is because we don't have hardlinks there, so we don't need to consider them (see below)
                    if (is_resource($existingStream)) {
                        fclose($existingStream);
                    }
                    $storage->writeStream($path, $src);
                } else {
                    // We don't open a stream on existing files, because they could be possibly used by versions
                    // using hardlinks, so it's safer to write them to a temp file first, so the inode and therefore
                    // also the versioning information persists. Using the stream on the existing file would overwrite the
                    // contents of the inode and therefore leads to wrong version data
                    fclose($existingStream);
                    $pathInfo = pathinfo($this->getFilename());
                    $tempFilePath = $this->getRealPath() . uniqid('temp_');
                    if ($pathInfo['extension'] ?? false) {
                        $tempFilePath .= '.' . $pathInfo['extension'];
                    }

                    $storage->writeStream($tempFilePath, $src);
                    $storage->delete($path);
                    $storage->move($tempFilePath, $path);
                }

                //generate & save checksum in custom settings
                $this->generateChecksum();

                // delete old legacy file if exists
                $dbPath = $this->getDao()->getCurrentFullPath();
                if ($dbPath && $dbPath !== $path && $storage->fileExists($dbPath)) {
                    $storage->delete($dbPath);
                }

                if (!is_resource($src)) {
                    $src = $this->getStream();
                }

                $mimeType = null;

                try {
                    $mimeType = $storage->mimeType($path);
                } catch (FilesystemException $e) {
                    // ignore, fallback
                }

                if (!$mimeType || $mimeType === 'application/octet-stream') {
                    $mimeType = (new MimeTypeHelper())->guessMimeType($src) ?? 'application/octet-stream';
                }

                $mimeType = self::resolveMimeTypeFromMapping($mimeType, $this->getFilename());
                $mimeTypeEvent = new ResolveMimeTypeEvent($this->getFilename(), $mimeType, $this, !($params['isUpdate'] ?? false));
                $this->dispatchEvent($mimeTypeEvent, AssetEvents::RESOLVE_MIME_TYPE);
                $mimeType = $mimeTypeEvent->getMimeType();

                $this->setMimeType($mimeType);
                $this->closeStream(); // set stream to null, so that the source stream isn't used anymore after saving

                // set type
                $type = self::getTypeFromMimeMapping($mimeType, $this->getFilename());
                if ($type != $this->getType()) {
                    $this->setType($type);
                    $typeChanged = true;
                }

                // not only check if the type is set but also if the implementation can be found
                $className = Pimcore::getContainer()->get('pimcore.class.resolver.asset')->resolve($type);

                if (!self::getModelFactory()->supports($className)) {
                    throw new Exception('unable to resolve asset implementation with type: ' . $this->getType());
                }
            }
        } else {
            $storage->createDirectory($path);
        }

        if (!$this->getType()) {
            $this->setType('unknown');
        }

        $this->postPersistData();

        if ($this->isFieldDirty('properties')) {
            // save properties
            $properties = $this->getProperties();
            $this->getDao()->deleteAllProperties();
            foreach ($properties as $property) {
                if (!$property->getInherited()) {
                    $property->setDao(null);
                    $property->setCid($this->getId());
                    $property->setCtype('asset');
                    $property->setCpath($this->getRealFullPath());
                    $property->save();
                }
            }
        }

        $this->getDao()->update();

        // set asset to registry
        $cacheKey = self::getCacheKey($this->getId());
        RuntimeCache::set($cacheKey, $this);
        if (static::class === Asset::class || $typeChanged) {
            // get concrete type of asset
            // this is important because at the time of creating an asset it's not clear which type (resp. class) it will have
            // the type (image, document, ...) depends on the mime-type
            RuntimeCache::set($cacheKey, null);
            Asset::getById($this->getId()); // call it to load it to the runtime cache again
        }

        $this->closeStream();
    }

    /**
     * @internal
     */
    protected function postPersistData(): void
    {
        // hook for the save process, can be overwritten in implementations, such as Image
    }

    /**
     * Whether the configured versioning policy (`assets.versions.steps` / `assets.versions.days`) allows the creation
     * of versions at all: it does unless a limit is configured and set to 0, meaning that no versions are kept.
     *
     * @internal
     */
    public static function isVersionCreationEnabledByConfig(): bool
    {
        $versionsConfig = SystemSettingsConfig::get()['assets']['versions'] ?? [];

        return (is_null($versionsConfig['days'] ?? null) && is_null($versionsConfig['steps'] ?? null))
            || !empty($versionsConfig['steps'])
            || !empty($versionsConfig['days']);
    }

    /**
     * Whether the creation of a version is skipped when an asset is added,
     * see `pimcore.assets.versions.skip_initial_version`
     *
     * @internal
     */
    public static function isInitialVersionSkipped(): bool
    {
        return (bool) (Config::getSystemConfiguration('assets')['versions']['skip_initial_version'] ?? false);
    }

    /**
     * Whether the persisted state may still have to be versioned before a modification: the option is enabled, or the
     * asset was added without a version while it was enabled
     */
    private function isVersionOfPersistedStatePending(): bool
    {
        return self::isInitialVersionSkipped() || (bool) $this->getCustomSetting(self::CUSTOM_SETTING_INITIAL_VERSION_SKIPPED);
    }

    /**
     * Runs saveVersionOfPersistedState() in a transaction of its own (retried like a regular save), so that the check for
     * existing versions and the creation of the version are serialized by the row lock of the asset.
     *
     * @throws Exception
     */
    private function saveVersionOfPersistedStateInTransaction(): void
    {
        /** @var Version|null $version assigned by reference in the closures below */
        $version = null;

        $this->retryableTransaction(
            retryableFunc: function () use (&$version): void {
                $version = $this->saveVersionOfPersistedState();
            },
            onBeforeRetry: function () use (&$version): void {
                // the transaction was rolled back after the version was written (e.g. its commit failed), so its row
                // is gone, but its storage files are not transactional and have to be removed
                if ($version instanceof Version) {
                    $this->deleteStorageFilesOfRolledBackVersion($version);
                }
                $version = null;
            }
        );

        // the persisted state is versioned (or the asset had versions already), so the marker of the skipped initial
        // version is obsolete; it is removed from the database with the modification that is saved next
        if ($this->getCustomSetting(self::CUSTOM_SETTING_INITIAL_VERSION_SKIPPED) && $this->getDao()->hasVersionsForUpdate()) {
            $this->removeCustomSetting(self::CUSTOM_SETTING_INITIAL_VERSION_SKIPPED);
        }
    }

    private function deleteStorageFilesOfRolledBackVersion(Version $version): void
    {
        try {
            $version->delete();
        } catch (Throwable $e) {
            Logger::error(sprintf(
                'Unable to clean up the storage files of the rolled back version %d of asset %d: %s',
                $version->getId(),
                $this->getId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * Creates a version of the state of this asset as it is currently persisted in the database and on the storage,
     * but only if the asset doesn't have any versions yet. This is used when no version was created on adding the
     * asset (see `pimcore.assets.versions.skip_initial_version`) and the asset is now modified for the first time.
     *
     * If versioning is disabled for the current process (see Version::disable()), the persisted state is still
     * versioned when the binary data is about to be replaced, because there is no version of the upload which would
     * keep the original binary data restorable otherwise. Changes without new binary data are not versioned then, so
     * saves that only enrich an asset with derived data (e.g. AssetUpdateTasksHandler) don't create any version.
     *
     * @internal
     *
     * @throws Exception
     */
    protected function saveVersionOfPersistedState(): ?Version
    {
        $versioningDisabled = !Version::isEnabled();

        // the same versioning policy applies as for regular saves, see saveVersion()
        if (($versioningDisabled && !$this->getDataChanged()) || !$this->getId()) {
            return null;
        }

        // hasVersionsForUpdate() locks the asset row, so concurrent first modifications of the same asset are
        // serialized here and exactly one of them creates the version of the persisted state. It has to be the first
        // read of the transaction (see there), so the config, which may be read from the database, is checked after it
        if ($this->getDao()->hasVersionsForUpdate() || !self::isVersionCreationEnabledByConfig()) {
            return null;
        }

        $persisted = new Asset();

        try {
            $persisted->getDao()->getById($this->getId());
        } catch (NotFoundException) {
            // the id is set, but no asset is persisted under it (Asset\WebDAV\Tree::move() re-uses the id of a just
            // deleted asset for the destination it rebuilds), so there is no persisted state that could be versioned
            return null;
        }

        if ($persisted->getType() === 'folder') {
            return null;
        }

        $className = Pimcore::getContainer()->get('pimcore.class.resolver.asset')->resolve($persisted->getType());
        if (get_class($persisted) !== $className) {
            /** @var Asset $persisted */
            $persisted = self::getModelFactory()->build($className);
            $persisted->getDao()->getById($this->getId());
        }

        // open the stream of the persisted binary data before anything else happens, so that the version definitely
        // contains the binary data as it is currently on the storage (even if this save moves or renames the asset)
        $persisted->stream = $this->readPersistedBinaryData($persisted->getRealFullPath());
        $persisted->getStream();

        // the marker of the skipped initial version is not part of the versioned state
        $persisted->removeCustomSetting(self::CUSTOM_SETTING_INITIAL_VERSION_SKIPPED);

        // Version::save() relies on Asset::getById() (runtime cache) for the path correction in __wakeup(), which
        // would return the instance currently being saved (possibly already carrying a new path), so the persisted
        // instance temporarily takes its place in the runtime cache
        $cacheKey = self::getCacheKey($this->getId());
        $wasCached = RuntimeCache::isRegistered($cacheKey);
        $cachedInstance = $wasCached ? RuntimeCache::get($cacheKey) : null;
        RuntimeCache::set($cacheKey, $persisted);

        if ($versioningDisabled) {
            Version::enable();
        }

        try {
            $assetsConfig = SystemSettingsConfig::get()['assets'];
            $saveStackTrace = !($assetsConfig['versions']['disable_stack_trace'] ?? false);

            return $persisted->doSaveVersion(null, false, $saveStackTrace);
        } catch (Throwable $e) {
            // Version::save() may fail after its row and storage files were written (e.g. in a POST_SAVE listener)
            $this->deletePartiallySavedVersionsOfPersistedState();

            throw $e;
        } finally {
            if ($versioningDisabled) {
                Version::disable();
            }
            if ($wasCached) {
                RuntimeCache::set($cacheKey, $cachedInstance);
            } else {
                RuntimeCache::getInstance()->offsetUnset($cacheKey);
            }
            $persisted->closeStream();
        }
    }

    /**
     * Opens the persisted binary data for the version of the persisted state. Unlike getStream(), a read error is not
     * replaced by an empty placeholder, since the data would be overwritten right after and be lost for good.
     *
     * @return resource|null null if there is no binary data on the storage, so there is nothing to preserve
     *
     * @throws Exception
     */
    private function readPersistedBinaryData(string $path)
    {
        $storage = Storage::get('asset');

        try {
            return $storage->readStream($path);
        } catch (FilesystemException $e) {
            if (!$storage->fileExists($path)) {
                return null;
            }

            throw new Exception(sprintf(
                'Unable to read the binary data of asset %d to version its persisted state before it is modified for the first time, the asset is not saved to keep its original data: %s',
                $this->getId(),
                $e->getMessage()
            ), 0, $e);
        }
    }

    /**
     * Removes the version of the persisted state, including its non-transactional storage files, if saving it failed
     * after it was (partially) written. The asset had no versions and its row is locked (see
     * saveVersionOfPersistedStateInTransaction()), so all versions of the asset belong to the failed attempt.
     */
    private function deletePartiallySavedVersionsOfPersistedState(): void
    {
        try {
            $listing = new Version\Listing();
            $listing->setCondition('cid = ? AND ctype = ?', [$this->getId(), 'asset']);

            foreach ($listing->load() as $version) {
                $version->delete();
            }
        } catch (Throwable $e) {
            Logger::error(sprintf(
                'Unable to clean up the partially saved version of the persisted state of asset %d: %s',
                $this->getId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * The binary data is written to the storage before the version is saved and the storage isn't transactional,
     * so the `existingVersion` save parameter is validated before anything is changed: the version must belong to
     * this asset and keep its binary data (see Version::save())
     *
     * @throws InvalidArgumentException
     */
    private function assertExistingVersionCanBeWritten(array $parameters): void
    {
        $existingVersion = $this->resolveExistingVersionParameter($parameters);
        if ($existingVersion === null || $this->getType() === 'folder') {
            return;
        }

        $binaryFileHash = $existingVersion->getBinaryFileHash();
        if ($binaryFileHash === null) {
            return;
        }

        $ctx = hash_init('sha3-512');
        hash_update_stream($ctx, $this->getStream());
        if (!hash_equals($binaryFileHash, hash_final($ctx))) {
            throw new InvalidArgumentException(sprintf(
                'The binary data of asset %d differs from the one of version %d, it can only be saved as a new version',
                $this->getId(),
                $existingVersion->getId()
            ));
        }
    }

    /**
     * Accepts an additional optional argument `array $parameters = []` (read via func_get_arg())
     * with custom arguments that are passed on to the versioning events; `existingVersion` (Version, internal)
     * writes the version data into that version instead of creating a new one. It will become a regular
     * method parameter in the next major version.
     *
     * @param string|null $versionNote version note
     *
     * @throws Exception
     */
    public function saveVersion(bool $setModificationDate = true, bool $saveOnlyVersion = true, ?string $versionNote = null /* , array $parameters = [] */): ?Version
    {
        // TODO: promote $parameters to a regular signature parameter in the next major version (2027.1)
        $parameters = 4 <= func_num_args() ? func_get_arg(3) : [];
        if (!is_array($parameters)) {
            throw new TypeError(sprintf('%s(): Argument #4 ($parameters) must be of type array, %s given', __METHOD__, get_debug_type($parameters)));
        }
        $coreParameters = ['saveVersionOnly' => true];
        $eventParameters = array_merge($parameters, $coreParameters);
        $existingVersion = $this->resolveExistingVersionParameter($parameters);

        try {
            // hook should be also called if "save only new version" is selected
            if ($saveOnlyVersion) {
                $event = new AssetEvent($this, $eventParameters);
                $this->dispatchEvent($event, AssetEvents::PRE_UPDATE);
                $eventParameters = $event->getArguments();
            }

            // set date
            if ($setModificationDate) {
                $this->setModificationDate(time());
            }

            // scheduled tasks are saved always, they are not versioned!
            $this->saveScheduledTasks();

            // create version
            $version = null;

            // with `pimcore.assets.versions.skip_initial_version`, an asset without versions has to get a version of
            // its persisted state first, the version created here would prevent that on the next save() otherwise
            if ($saveOnlyVersion && Version::isEnabled() && $this->getType() !== 'folder' && $this->isVersionOfPersistedStatePending()) {
                $this->saveVersionOfPersistedStateInTransaction();
            }

            // only create a new version if there is at least 1 allowed
            // or if saveVersion() was called directly (it's a newer version of the asset)
            // with an existing version that version is written into, no version is added
            if (self::isVersionCreationEnabledByConfig() || $setModificationDate || $existingVersion !== null) {
                $assetsConfig = SystemSettingsConfig::get()['assets'];
                $saveStackTrace = !($assetsConfig['versions']['disable_stack_trace'] ?? false);
                $version = $this->doSaveVersion($versionNote, $saveOnlyVersion, $saveStackTrace, false, $existingVersion);
            }

            // hook should be also called if "save only new version" is selected
            if ($saveOnlyVersion) {
                $event = new AssetEvent($this, array_merge($eventParameters, $coreParameters));
                $this->dispatchEvent($event, AssetEvents::POST_UPDATE);
            }

            return $version;
        } catch (Exception $e) {
            $event = new AssetEvent($this, array_merge($eventParameters, $coreParameters, ['exception' => $e]));
            $this->dispatchEvent($event, AssetEvents::POST_UPDATE_FAILURE);

            throw $e;
        }
    }

    public function getFullPath(): string
    {
        $path = $this->getPath() . $this->getFilename();

        if (Tool::isFrontend()) {
            return $this->getFrontendFullPath();
        }

        return $path;
    }

    /**
     * Returns the frontend URL path of the asset: the full path prefixed with
     * `pimcore.assets.frontend_prefixes.source` and passed through the FrontendEvents::ASSET_PATH
     * event, regardless of the current context (frontend request, admin, CLI, workers).
     * getFullPath() returns the same value in a frontend context only.
     */
    public function getFrontendFullPath(): string
    {
        $path = $this->getPath() . $this->getFilename();

        $prefix = Config::getSystemConfiguration('assets')['frontend_prefixes']['source'];
        if ($prefix !== '' && $prefix !== null) {
            // a prefix pointing straight at the storage (CDN/bucket) needs the pre-move physical
            // path while a queued folder move is pending; a prefix served through Pimcore keeps
            // the logical path (storage_operation_queue.resolve_frontend_paths: false)
            $path = Pimcore::getContainer()->get(FrontendPathResolver::class)->resolvePhysicalPath($path, $this->getModificationDate());
        }

        $path = urlencode_ignore_slash($path);
        $path = $prefix . $path;

        $event = new GenericEvent($this, [
            'frontendPath' => $path,
        ]);

        $this->dispatchEvent($event, FrontendEvents::ASSET_PATH);

        return $event->getArgument('frontendPath');
    }

    public function getRealPath(): ?string
    {
        return $this->path;
    }

    public function getRealFullPath(): string
    {
        $path = $this->getRealPath() . $this->getFilename();

        return $path;
    }

    public function getSiblings(): Listing
    {
        if ($this->siblings === null) {
            if ($this->getParentId()) {
                $list = new Asset\Listing();
                $list->addConditionParam('parentId = ?', $this->getParentId());
                if ($this->getId()) {
                    $list->addConditionParam('id != ?', $this->getId());
                }
                $list->setOrderKey('filename');
                $list->setOrder('asc');
                $this->siblings = $list;
            } else {
                $list = new Asset\Listing();
                $list->setAssets([]);
                $this->siblings = $list;
            }
        }

        return $this->siblings;
    }

    public function hasSiblings(): bool
    {
        return $this->getDao()->hasSiblings();
    }

    public function hasChildren(): bool
    {
        return false;
    }

    public function getChildren(): Listing
    {
        return (new Listing())->setAssets([]);
    }

    /**
     * @throws FilesystemException
     */
    private function deletePhysicalFile(): void
    {
        $storage = Storage::get('asset');
        if ($this->getType() != 'folder') {
            $storage->delete($this->getRealFullPath());
        } else {
            $storage->deleteDirectory($this->getRealFullPath());
        }
    }

    public function delete(bool $isNested = false): void
    {
        if ($this->getId() == 1) {
            throw new Exception('root-node cannot be deleted');
        }

        $this->retryableTransaction(
            beforeRetryables: function () {
                $this->dispatchEvent(new AssetEvent($this), AssetEvents::PRE_DELETE);
            },
            retryableFunc: function () {
                $this->closeStream();

                // remove children
                if ($this->hasChildren()) {
                    foreach ($this->getChildren() as $child) {
                        $child->delete(true);
                    }
                }

                // Dispatch Symfony Message Bus to delete versions - bounded to the versions
                // existing right now, so a later re-use of this id (WebDAV delete-log restore)
                // does not lose versions created after the restore. The bound is captured FOR
                // UPDATE inside this delete transaction, so a concurrent saveVersion() cannot
                // slip a version above the bound before the delete commits
                Pimcore::getContainer()->get('messenger.bus.pimcore-core')->dispatch(
                    new VersionDeleteMessage(
                        Service::getElementType($this),
                        $this->getId(),
                        Version::getHighestIdForElement(Service::getElementType($this), $this->getId(), true) ?? 0
                    )
                );

                // remove all properties
                $this->getDao()->deleteAllProperties();

                // remove all tasks
                $this->getDao()->deleteAllTasks();

                // remove dependencies
                $d = $this->getDependencies();
                $d->cleanAllForElement($this);

                // remove from resource
                $this->getDao()->delete();

            },
            onCommit: function () use ($isNested) {
                // remove file on filesystem
                if (!$isNested) {
                    $fullPath = $this->getRealFullPath();
                    if ($fullPath != '/..' && !strpos($fullPath,
                        '/../') && $this->getKey() !== '.' && $this->getKey() !== '..') {
                        $this->deletePhysicalFile();
                    }

                    //remove target parent folder preview thumbnails
                    $this->clearFolderThumbnails($this);
                }
                $this->clearThumbnails(true);

                // empty asset cache
                $this->clearDependentCache();

                // clear asset from registry
                RuntimeCache::set(self::getCacheKey($this->getId()), null);

                $this->dispatchEvent(new AssetEvent($this), AssetEvents::POST_DELETE);
            },
            onFailure: function ($e) {
                $failureEvent = new AssetEvent($this);
                $failureEvent->setArgument('exception', $e);
                $this->dispatchEvent($failureEvent, AssetEvents::POST_DELETE_FAILURE);
            }
        );
    }

    public function clearDependentCache(array $additionalTags = []): void
    {
        try {
            $tags = [$this->getCacheTag(), 'asset_properties', 'output'];
            $tags = array_merge($tags, $additionalTags);

            Cache::clearTags($tags);
        } catch (Exception $e) {
            Logger::crit((string) $e);
        }
    }

    public function getFilename(): ?string
    {
        return $this->filename;
    }

    public function getKey(): ?string
    {
        return $this->getFilename();
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @return $this
     */
    public function setFilename(string $filename): static
    {
        $this->filename = $filename;

        return $this;
    }

    public function setKey(string $key): static
    {
        return $this->setFilename($key);
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    /**
     * @return string|false
     */
    public function getData(): bool|string
    {
        $stream = $this->getStream();
        if ($stream) {
            return stream_get_contents($stream);
        }

        return '';
    }

    /**
     * @return $this
     */
    public function setData(mixed $data): static
    {
        $handle = tmpfile();
        fwrite($handle, $data);
        $this->setStream($handle);

        return $this;
    }

    /**
     * @return resource|null
     */
    public function getStream()
    {
        if ($this->stream) {
            if (get_resource_type($this->stream) !== 'stream') {
                $this->stream = null;
            } elseif (!@rewind($this->stream)) {
                $this->stream = null;
            }
        }

        if (!$this->stream && $this->getType() !== 'folder') {
            try {
                $this->stream = Storage::get('asset')->readStream($this->getRealFullPath());
                $this->streamIsPlaceholder = false;
            } catch (Exception $e) {
                Logger::error('Unable to read the data of asset ' . $this->getRealFullPath() . ' from storage, returning an empty placeholder stream instead: ' . $e);
                $this->stream = tmpfile();
                $this->streamIsPlaceholder = true;
            }
        }

        return $this->stream;
    }

    /**
     * Returns true if the stream returned by getStream() is an empty placeholder that was substituted
     * because the asset's binary data could not be read from storage (e.g. the file is missing),
     * false if the stream contains the asset's actual data.
     */
    public function isStreamPlaceholder(): bool
    {
        return $this->streamIsPlaceholder;
    }

    public function getChecksum(): string
    {
        if (!$checksum = $this->getCustomSetting('checksum')) {
            $this->generateChecksum();
            $checksum = $this->getCustomSetting('checksum');
        }

        // generateChecksum may fail to set the checksum, in which case we fall back to empty string.
        return $checksum ?? '';
    }

    /**
     * @internal
     */
    public function generateChecksum(): void
    {
        try {
            $this->setCustomSetting('checksum', Storage::get('asset')->checksum($this->getRealFullPath()));
        } catch (UnableToProvideChecksum $e) {
            // There are circumstances in which the adapter is unable to calculate the checksum for a given file.
            // In those cases, we ignore the exception.
            Logger::error((string) $e);

            return;
        }
        $this->getDao()->updateCustomSettings();
    }

    /**
     * @param resource|null $stream
     *
     * @return $this
     */
    public function setStream($stream): static
    {
        // close existing stream
        if ($stream !== $this->stream) {
            $this->closeStream();
        }

        if (is_resource($stream)) {
            $this->setDataChanged();
            $this->setDataModificationDate(time());
            $this->stream = $stream;
            $this->streamIsPlaceholder = false;

            $isRewindable = @rewind($this->stream);

            if (!$isRewindable) {
                $tempFile = $this->getLocalFileFromStream($this->stream);
                $dest = fopen($tempFile, 'rb', false, File::getContext());
                $this->stream = $dest;
            }
        } elseif (is_null($stream)) {
            $this->stream = null;
            $this->streamIsPlaceholder = false;
        }

        return $this;
    }

    private function closeStream(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
            $this->stream = null;
        }
        $this->streamIsPlaceholder = false;
    }

    public function getDataChanged(): bool
    {
        return $this->dataChanged;
    }

    /**
     * @return $this
     */
    public function setDataChanged(bool $changed = true): static
    {
        $this->dataChanged = $changed;

        return $this;
    }

    public function getVersions(): array
    {
        if ($this->versions === null) {
            $this->setVersions($this->getDao()->getVersions());
        }

        return $this->versions;
    }

    /**
     * @param Version[] $versions
     *
     * @return $this
     */
    public function setVersions(array $versions): static
    {
        $this->versions = $versions;

        return $this;
    }

    /**
     * @internal
     *
     * @param bool $keep whether to delete this file on shutdown or not
     *
     * @throws Exception
     */
    public function getTemporaryFile(bool $keep = false): string
    {
        return self::getTemporaryFileFromStream($this->getStream(), $keep);
    }

    /**
     * @internal
     *
     * @throws Exception
     */
    public function getLocalFile(): string
    {
        return self::getLocalFileFromStream($this->getStream());
    }

    private function refreshCustomSettings(): void
    {
        if ($this->customSettingsNeedRefresh === true) {
            $customSettings = $this->getDao()->getCustomSettings();
            $this->setCustomSettings($customSettings);
            $this->customSettingsNeedRefresh = false;
        }
    }

    /**
     * @return $this
     */
    public function setCustomSetting(string $key, mixed $value): static
    {
        $this->refreshCustomSettings();
        $this->customSettings[$key] = $value;

        return $this;
    }

    public function getCustomSetting(string $key): mixed
    {
        $this->refreshCustomSettings();

        return $this->customSettings[$key] ?? null;
    }

    public function removeCustomSetting(string $key): void
    {
        $this->refreshCustomSettings();
        unset($this->customSettings[$key]);
    }

    public function getCustomSettings(): array
    {
        $this->refreshCustomSettings();

        return $this->customSettings;
    }

    /**
     * @return $this
     */
    public function setCustomSettings(mixed $customSettings): static
    {
        if (
            is_string($customSettings) &&
            $customSettings !== ''
        ) {
            if (strlen($customSettings) > 10e6) {
                $this->customSettingsCanBeCached = false;
            }
            $customSettings = Serialize::fromJson($customSettings);
        }

        if ($customSettings instanceof stdClass) {
            $customSettings = (array)$customSettings;
        }

        if (!is_array($customSettings)) {
            $customSettings = [];
        }

        $this->customSettings = $customSettings;

        return $this;
    }

    public function getMimeType(): ?string
    {
        return $this->mimetype;
    }

    /**
     * @return $this
     */
    public function setMimeType(string $mimetype): static
    {
        $this->mimetype = $mimetype;

        return $this;
    }

    /**
     * @param array $metadata for each array item: mandatory keys: name, type - optional keys: data, language
     *
     * @return $this
     *
     * @internal
     *
     */
    public function setMetadataRaw(array $metadata): static
    {
        $this->metadata = $metadata;
        if ($this->metadata) {
            $this->setHasMetaData(true);
        }

        return $this;
    }

    /**
     * @param array[]|stdClass[] $metadata for each array item: mandatory keys: name, type - optional keys: data, language
     *
     * @return $this
     */
    public function setMetadata(array $metadata): static
    {
        $this->metadata = [];
        $this->setHasMetaData(false);
        if (!empty($metadata)) {
            foreach ($metadata as $metaItem) {
                $metaItem = (array)$metaItem; // also allow object with appropriate keys
                $this->addMetadata($metaItem['name'], $metaItem['type'], $metaItem['data'] ?? null, $metaItem['language'] ?? null);
            }
        }

        return $this;
    }

    public function getHasMetaData(): bool
    {
        return $this->hasMetaData;
    }

    /**
     * @return $this
     */
    public function setHasMetaData(bool $hasMetaData): static
    {
        $this->hasMetaData = $hasMetaData;

        return $this;
    }

    /**
     * @param string $type can be "asset", "checkbox", "date", "document", "input", "object", "select" or "textarea"
     *
     * @return $this
     */
    public function addMetadata(string $name, string $type, mixed $data = null, ?string $language = null): static
    {
        if ($name && $type) {
            $tmp = [];
            $name = str_replace('~', '---', $name);

            foreach ($this->metadata as $item) {
                if ($item['name'] != $name || $language != $item['language']) {
                    $tmp[] = $item;
                }
            }

            $item = [
                'name' => $name,
                'type' => $type,
                'data' => $data,
                'language' => $language,
            ];

            $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');

            try {
                /** @var Data $instance */
                $instance = $loader->build($item['type']);
                $transformedData = $instance->transformSetterData($data, $item);
                $item['data'] = $transformedData;
            } catch (UnsupportedException $e) {
            }

            $tmp[] = $item;
            $this->metadata = $tmp;

            $this->setHasMetaData(true);
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function removeMetadata(string $name, ?string $language = null): static
    {
        if ($name) {
            $tmp = [];
            $name = str_replace('~', '---', $name);

            foreach ($this->metadata as $item) {
                if ($item['name'] === $name && ($language == $item['language'] || $language === '*')) {
                    continue;
                }
                $tmp[] = $item;
            }

            $this->metadata = $tmp;
            $this->setHasMetaData(!empty($this->metadata));
        }

        return $this;
    }

    public function getMetadata(?string $name = null, ?string $language = null, bool $strictMatchLanguage = false, bool $raw = false): mixed
    {
        $preEvent = new AssetEvent($this);
        $preEvent->setArgument('metadata', $this->metadata);
        $this->dispatchEvent($preEvent, AssetEvents::PRE_GET_METADATA);
        $this->metadata = $preEvent->getArgument('metadata');

        if ($name) {
            return $this->getMetadataByName($name, $language, $strictMatchLanguage, $raw);
        }

        $metaData = $this->getObjectVar('metadata');
        $result = [];
        $metaDataWithLanguage = [];
        if (is_array($metaData)) {
            foreach ($metaData as $md) {
                $md = (array)$md;

                if ((empty($md['language']) && !$strictMatchLanguage) || ($language == $md['language']) || !$language) {
                    if (!$raw) {
                        $md['data'] = $this->transformMetadata($md);
                    }
                    $result[] = $md;
                }

                if (!empty($md['language'])) {
                    $metaDataWithLanguage[$md['language']][$md['name']] = $md;
                }
            }
        }

        if ($language && !$strictMatchLanguage) {
            foreach ($result as $key => &$item) {
                if (!$item['language'] && isset($metaDataWithLanguage[$language][$item['name']])) {
                    $itemWithLanguage = $metaDataWithLanguage[$language][$item['name']];
                    if (!in_array($itemWithLanguage, $result)) {
                        $item = $itemWithLanguage;
                    } else {
                        unset($result[$key]);
                    }
                }
            }
        }

        return $result;
    }

    private function transformMetadata(array $metaData): mixed
    {
        $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');
        $transformedData = $metaData['data'];

        // rows with an empty type (e.g. an out-of-enum value stored as '') have no data type to transform with
        if (empty($metaData['type'])) {
            return $transformedData;
        }

        try {
            /** @var Data $instance */
            $instance = $loader->build($metaData['type']);
            $transformedData = $instance->transformGetterData($metaData['data'], $metaData);
        } catch (UnsupportedException $e) {
            Logger::error((string) $e);
        }

        return $transformedData;
    }

    protected function getMetadataByName(
        string $name,
        ?string $language = null,
        bool $strictMatchLanguage = false,
        bool $raw = false
    ): mixed {
        $result = null;
        $data = null;
        if ($language === null) {
            $language = Pimcore::getContainer()->get(LocaleServiceInterface::class)->findLocale();
        }

        foreach ($this->metadata as $md) {
            if ($md['name'] == $name) {
                if ($language == $md['language']) {
                    $data = $md;

                    break;
                }

                // Keep scanning for an exact language match before settling for the
                // language-less fallback, since it may appear earlier in the array.
                if ($data === null && empty($md['language']) && !$strictMatchLanguage) {
                    $data = $md;
                }
            }
        }

        if ($data) {
            $result = $raw ? $data : $this->transformMetadata($data);
        }

        return $result;
    }

    public function getFileSize(bool $formatted = false, int $precision = 2): int|string
    {
        try {
            $bytes = Storage::get('asset')->fileSize($this->getRealFullPath());
        } catch (Exception $e) {
            Logger::error('Unable to determine the file size of asset ' . $this->getRealFullPath() . ': ' . $e);
            $bytes = 0;
        }

        if ($formatted) {
            return formatBytes($bytes, $precision);
        }

        return $bytes;
    }

    public function getParent(): ?Asset
    {
        $parent = parent::getParent();

        return $parent instanceof Asset ? $parent : null;
    }

    public function setParent(?ElementInterface $parent): static
    {
        /** @var Pimcore\Model\Element\AbstractElement $parent */
        $this->parent = $parent;
        if ($parent instanceof Asset) {
            $this->parentId = $parent->getId();
        }

        return $this;
    }

    public function __wakeup(): void
    {
        if ($this->isInDumpState()) {
            // set current parent and path, this is necessary because the serialized data can have a different path than the original element (element was moved)
            $originalElement = Asset::getById($this->getId());
            if ($originalElement) {
                $this->setParentId($originalElement->getParentId());
                $this->setPath($originalElement->getRealPath());
            }
        }

        if ($this->isInDumpState() && $this->properties !== null) {
            $this->renewInheritedProperties();
        }

        if (!$this->isInDumpState() && $this->customSettingsCanBeCached === false) {
            $this->customSettingsNeedRefresh = true;
        }

        $this->setInDumpState(false);
    }

    public function __destruct()
    {
        // close open streams
        $this->closeStream();
    }

    public function resolveDependencies(): array
    {
        if (!Config::getSystemConfiguration()['dependency']['enabled']) {
            return [];
        }
        $dependencies = [parent::resolveDependencies()];

        if ($this->hasMetaData) {
            $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');

            foreach ($this->getMetadata() as $metaData) {
                if (!empty($metaData['data'])) {
                    /** @var ElementInterface $elementData */
                    $elementData = $metaData['data'];
                    $elementType = $metaData['type'];

                    try {
                        /** @var DataDefinitionInterface $implementation */
                        $implementation = $loader->build($elementType);
                        $dependencies[] = $implementation->resolveDependencies($elementData, $metaData);
                    } catch (UnsupportedException) {
                        //nothing to log here
                    }
                }
            }
        }

        return array_merge(...$dependencies);
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->parent = null;
        $this->versions = null;
        $this->siblings = null;
        $this->scheduledTasks = null;
        $this->closeStream();
    }

    public function clearThumbnails(bool $force = false): void
    {
        if ($this->getDataChanged() || $force) {
            foreach (['thumbnail', 'asset_cache'] as $storageName) {
                $storage = Storage::get($storageName);
                $storage->deleteDirectory($this->getRealPath() . $this->getId());
            }

            $this->getDao()->deleteFromThumbnailCache();
        }
    }

    /**
     * Moves a directory (a folder's subtree) on the given storage: attempts the native
     * move first (atomic and cheap where the adapter supports it, e.g. on the local
     * filesystem) and falls back to relocating the contents file by file.
     *
     * Whether the fallback is needed is decided by what is actually left at the old
     * path, never by the move() outcome alone: on some S3-compatible storages a
     * directory is exposed as a copyable zero-byte object at its bare key, so move()
     * reports success after relocating just that object while the entire subtree
     * stays at the old prefix.
     *
     * @throws FilesystemException
     */
    private function moveDirectoryOnStorage(FilesystemOperator $storage, string $oldPath): void
    {
        try {
            $storage->move($oldPath, $this->getRealFullPath());
        } catch (UnableToMoveFile) {
            // expected on storages without native directory rename - covered by the fallback below
        }

        if ($this->isStorageOperationQueueEnabled()) {
            // the queue-aware adapter owns the move: a returned move() is either a real native
            // rename or a queued operation whose source content must stay in place until the
            // processor drains it - the fallback must not touch it
            return;
        }

        if ($storage->directoryExists($oldPath)) {
            //update children, if the parent move did not (fully) relocate them
            $this->updateChildPaths($storage, $oldPath);
        }
    }

    /**
     * Moves the files back to the path that is still stored in the database after a save failed.
     *
     * Never throws, as the reason why the save failed is what has to be reported to the caller.
     */
    private function undoMoveOnStorage(string $currentPath, string $originalPath): void
    {
        $isLockedInOwnTransaction = false;

        try {
            // The rollback released the lock on the row of this asset, so it is locked again until the files are back:
            // another process must not save a different path meanwhile. In a transaction of the caller only the
            // savepoint was rolled back, which keeps the lock
            if (!Db::get()->isTransactionActive()) {
                $this->beginTransaction();
                $isLockedInOwnTransaction = true;
            }

            $this->moveBackToPersistedPath($currentPath, $originalPath);

            if ($isLockedInOwnTransaction) {
                $this->commit();
            }
        } catch (Throwable $e) {
            Logger::crit(sprintf(
                'Unable to move the files of asset %d back from %s to %s after a failed save, check at which path they are: %s',
                $this->getId(),
                $currentPath,
                $originalPath,
                $e->getMessage()
            ));

            if ($isLockedInOwnTransaction && Db::get()->isTransactionActive()) {
                try {
                    $this->rollBack();
                } catch (Exception $rollbackException) {
                    Logger::info((string) $rollbackException);
                }
            }
        }
    }

    /**
     * @throws Exception
     * @throws FilesystemException
     */
    private function moveBackToPersistedPath(string $currentPath, string $originalPath): void
    {
        $persistedPath = $this->getDao()->getCurrentFullPathForUpdate();
        if ($persistedPath === $currentPath) {
            // the commit reached the database although it reported an error (e.g. a lost connection)
            return;
        }
        if ($persistedPath !== $originalPath) {
            throw new RuntimeException(sprintf('The path in the database is %s', $persistedPath ?? 'unknown'));
        }

        $storage = Storage::get('asset');
        $isQueueEnabled = $this->isStorageOperationQueueEnabled();

        if (!$this instanceof Folder) {
            // never overwrite a file at the original path, and an asset can be without a file at all
            if (!$storage->fileExists($originalPath) && $storage->fileExists($currentPath)) {
                $storage->move($currentPath, $originalPath);
            }

            return;
        }

        if ($isQueueEnabled && $storage->directoryExists($originalPath)) {
            // the folder was not moved physically: its queued move was rolled back together with the database
            return;
        }

        try {
            $storage->move($currentPath, $originalPath);
        } catch (UnableToMoveFile) {
            // expected on storages without native directory rename - covered by the fallback below
        }

        if (!$isQueueEnabled && $storage->directoryExists($currentPath)) {
            $this->moveBackFileByFile($storage, $currentPath, $originalPath);
        }
    }

    /**
     * Unlike updateChildPaths(), files that were moved stay at the original path when another one cannot be moved.
     *
     * @throws FilesystemException
     */
    private function moveBackFileByFile(FilesystemOperator $storage, string $currentPath, string $originalPath): void
    {
        $isComplete = true;

        // the list is read completely before the first move, as the moves change what is listed
        foreach ($storage->listContents($currentPath, true)->toArray() as $child) {
            if ($child->isFile()) {
                $target = $originalPath . substr('/' . $child->path(), strlen($currentPath));
                $isComplete = $this->moveBackFile($storage, $child->path(), $target) && $isComplete;
            }
        }

        if ($isComplete) {
            $storage->deleteDirectory($currentPath);
        }
    }

    private function moveBackFile(FilesystemOperator $storage, string $source, string $target): bool
    {
        try {
            $storage->move($source, $target);

            return true;
        } catch (FilesystemException $e) {
            Logger::crit(sprintf(
                'Unable to move %s back to %s, it has to be moved manually: %s',
                $source,
                $target,
                $e->getMessage()
            ));

            return false;
        }
    }

    private function isStorageOperationQueueEnabled(): bool
    {
        return (bool) (Config::getSystemConfiguration('assets')['storage_operation_queue']['enabled'] ?? false);
    }

    /**
     * @throws FilesystemException
     */
    private function updateChildPaths(
        FilesystemOperator $storage,
        string $oldPath,
        ?string $newPath = null,
        bool $skipError = false
    ): void {
        if ($newPath === null) {
            $newPath = $this->getRealFullPath();
        }

        try {
            $movedFiles = [];
            $children = $storage->listContents($oldPath, true);
            $totalFiles = 0;

            /** @var \League\Flysystem\StorageAttributes $child */
            foreach ($children as $child) {
                if ($child instanceof \League\Flysystem\FileAttributes) {
                    ++$totalFiles;
                    $src  = $child['path'];
                    $dest = $newPath . substr('/' . $src, strlen($oldPath));

                    $storage->move($src, $dest);
                    $movedFiles[$dest] = $src;
                }
            }

            if ($totalFiles > 0) {
                $movedCount = count($movedFiles);

                if ($movedCount === $totalFiles) {
                    $storage->deleteDirectory($oldPath);
                } else {
                    \Pimcore\Logger::info(
                        sprintf(
                            'Moved %d/%d files from %s to %s. No exception was thrown for %d files,
                            so the source directory was not deleted.',
                            $movedCount, $totalFiles, $oldPath, $newPath, $totalFiles - $movedCount
                        )
                    );
                }
            }
        } catch (Throwable $e) {
            Logger::error(sprintf('Asset Move to %s failed: %s', $newPath, $e->getMessage()));

            if ($skipError) {
                return;
            }

            // rollback moved files, a file that cannot be moved back must not keep the others from it
            foreach ($movedFiles as $src => $dest) {
                $this->moveBackFile($storage, $src, $dest);
            }

            // trigger database rollback
            throw $e;
        }
    }

    /**
     * @throws FilesystemException
     */
    private function relocateThumbnails(string $oldPath): void
    {
        if ($this instanceof Folder) {
            $oldThumbnailsPath = $oldPath;
            $newThumbnailsPath = $this->getRealFullPath();
        } else {
            $oldThumbnailsPath = dirname($oldPath) . '/' . $this->getId();
            $newThumbnailsPath = $this->getRealPath() . $this->getId();
        }

        if ($oldThumbnailsPath === $newThumbnailsPath) {
            //path is equal, probably file name changed - so clear all thumbnails
            $this->clearThumbnails(true);
        } else {
            //remove source parent folder preview thumbnails
            $sourceFolder = Asset::getByPath(dirname($oldPath));
            if ($sourceFolder) {
                $this->clearFolderThumbnails($sourceFolder);
            }

            //remove target parent folder preview thumbnails
            $this->clearFolderThumbnails($this);

            foreach (['thumbnail', 'asset_cache'] as $storageName) {
                $this->moveThumbnailDirectoryOnStorage(Storage::get($storageName), $oldThumbnailsPath, $newThumbnailsPath);
            }
        }
    }

    /**
     * Moves one asset's (or folder's) thumbnail directory on the given storage - same
     * post-condition approach as moveDirectoryOnStorage(): the per-file fallback runs
     * based on what is left at the old path, not on the move() outcome; with the storage
     * operation queue enabled the adapter owns the operation instead.
     *
     * @throws FilesystemException
     */
    private function moveThumbnailDirectoryOnStorage(
        FilesystemOperator $storage,
        string $oldThumbnailsPath,
        string $newThumbnailsPath
    ): void {
        try {
            $this->moveThumbnailPath($storage, $oldThumbnailsPath, $newThumbnailsPath);
        } catch (UnableToMoveFile) {
            // expected on storages without native directory rename - covered by the fallback below
        }

        if (!$this->isStorageOperationQueueEnabled() && $storage->directoryExists($oldThumbnailsPath)) {
            //update children, if the parent move did not (fully) relocate them
            //if there is an error, we can ignore it
            $this->updateChildPaths($storage, $oldThumbnailsPath, $newThumbnailsPath, true);
        }
    }

    /**
     * Moves a thumbnail directory, checking alternate Unicode normalization forms of the
     * source path if the literal one doesn't exist. This covers cases where the DB-stored
     * path and the on-disk directory name ended up in different Unicode normalization forms
     * - e.g. because the original folder/file name was created on a macOS client, which
     * reports accented names in decomposed (NFD) form, while other parts of the stack
     * normalize to precomposed (NFC).
     *
     * The existing source is established via directoryExists() before moving, rather than
     * moving each candidate in turn and reacting to UnableToMoveFile: that exception also
     * covers destination, permission and backend failures, not just a missing source, so
     * catching it to decide "try the next Unicode form" could otherwise move an unrelated,
     * coincidentally-present legacy-form directory into $newPath on an unrelated failure.
     *
     * @throws UnableToMoveFile
     */
    private function moveThumbnailPath(FilesystemOperator $storage, string $oldPath, string $newPath): void
    {
        $candidates = array_unique(array_filter([
            $oldPath,
            Normalizer::normalize($oldPath, Normalizer::FORM_C) ?: null,
            Normalizer::normalize($oldPath, Normalizer::FORM_D) ?: null,
        ]));

        $source = $oldPath;
        foreach ($candidates as $candidate) {
            if ($storage->directoryExists($candidate)) {
                $source = $candidate;

                break;
            }
        }

        // None of the Unicode-form candidates exist (e.g. no thumbnails were ever
        // generated) - move the literal requested path so the caller sees the normal
        // "nothing to move" failure rather than one masked by this fallback.
        $storage->move($source, $newPath);
    }

    private function clearFolderThumbnails(Asset $asset): void
    {
        do {
            if ($asset instanceof Folder) {
                $asset->clearThumbnails(true);
            }

            $asset = $asset->getParent();
        } while ($asset !== null);
    }

    public function clearThumbnail(string $name): void
    {
        try {
            Storage::get('thumbnail')->deleteDirectory($this->getRealPath().'/'.$this->getId().'/image-thumb__'.$this->getId().'__'.$name);
            $this->getDao()->deleteFromThumbnailCache($name);
        } catch (Exception $e) {
            // noting to do
        }
    }

    /**
     * @internal
     * public because it's also used by pimcore/admin-ui-classic-bundle
     */
    public function addToUpdateTaskQueue(): void
    {
        if (!$this->getCustomSetting(self::CUSTOM_SETTING_PROCESSING_FAILED)) {
            $this->triggerUpdateTask();
        }
    }

    /**
     * @return bool whether an update task was dispatched - false if the asset's queue lock is held elsewhere
     *
     * @internal
     */
    public function triggerUpdateTask(): bool
    {
        /** @var LockInterface $lock */
        $lock = Pimcore::getContainer()->get(LockFactory::class)->createLock($this->getUpdateQueueLockId());
        if (!$lock->acquire()) {
            return false;
        }

        $bus = Pimcore::getContainer()->get('messenger.bus.pimcore-core');
        $message = new AssetUpdateTasksMessage($this->getId());

        $bus->dispatch($message);

        return true;
    }

    /**
     * @internal
     */
    public function getUpdateQueueLockId(): string
    {
        return 'asset-update-queue-' . $this->getId();
    }

    public function getFrontendPath(): string
    {
        $path = $this->getFullPath();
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
    public function addThumbnailFileToCache(string $localFile, string $filename, ThumbnailConfig $config): void
    {
        //try to get the dimensions with getimagesize because it is much faster than e.g. the Imagick-Adapter
        if ($imageSize = @getimagesize($localFile)) {
            $dimensions = [
                'width' => $imageSize[0],
                'height' => $imageSize[1],
            ];
        } else {
            //fallback to Default Adapter
            $image = \Pimcore\Image::getInstance();
            if ($image->load($localFile)) {
                $dimensions = [
                    'width' => $image->getWidth(),
                    'height' => $image->getHeight(),
                ];
            }
        }

        if (!empty($dimensions)) {
            $this->getDao()->addToThumbnailCache(
                $config->getName(),
                $filename,
                filesize($localFile),
                $dimensions['width'],
                $dimensions['height']
            );
        }
    }
}
