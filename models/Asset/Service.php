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

namespace Pimcore\Model\Asset;

use Exception;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use Pimcore;
use Pimcore\Config;
use Pimcore\Event\AssetEvents;
use Pimcore\Event\Model\AssetEvent;
use Pimcore\Loader\ImplementationLoader\Exception\UnsupportedException;
use Pimcore\Logger;
use Pimcore\Model;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Image\Thumbnail\Config as ThumbnailConfig;
use Pimcore\Model\Asset\Image\ThumbnailInterface;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\Data;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\IdRewriterInterface;
use Pimcore\Model\Element;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Exception\ThumbnailGenerationFailedException;
use Pimcore\Model\Tool\TmpStore;
use Pimcore\Tool\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @method \Pimcore\Model\Asset\Dao getDao()
 */
class Service extends Model\Element\Service
{
    /**
     * @internal
     *
     * @var array
     */
    public const GRID_SYSTEM_COLUMNS = [
        'preview', 'id', 'type', 'fullpath', 'filename', 'creationDate', 'modificationDate', 'size', 'mimetype',
    ];

    /**
     * How much of a delivered thumbnail is read to determine its dimensions, enough to reach the
     * frame header of a JPEG that carries an embedded color profile.
     */
    private const STATUS_CACHE_HEAD_BYTES = 262144;

    /**
     * @internal
     */
    protected ?Model\User $_user;

    /**
     * @internal
     */
    protected array $_copyRecursiveIds = [];

    public function __construct(?Model\User $user = null)
    {
        $this->_user = $user;
    }

    /**
     * @return Asset|Folder|null copied asset
     *
     * @throws Exception
     */
    public function copyRecursive(Asset $target, Asset $source, bool $initial = true): Asset|Folder|null
    {
        // avoid recursion
        if ($initial) {
            $this->_copyRecursiveIds = [];
        }
        if (in_array($source->getId(), $this->_copyRecursiveIds)) {
            return null;
        }

        $source->getProperties();

        // triggers actions before asset cloning
        $event = new AssetEvent($source, [
            'target_element' => $target,
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, AssetEvents::PRE_COPY);
        $target = $event->getArgument('target_element');

        /** @var Asset $new */
        $new = Element\Service::cloneMe($source);
        $new->setObjectVar('id', null);
        if ($new instanceof Asset\Folder) {
            $new->setChildren(null);
        }

        $new->setFilename(Element\Service::getSafeCopyName($new->getFilename(), $target));
        $new->setParentId($target->getId());
        $new->setUserOwner($this->_user ? $this->_user->getId() : 0);
        $new->setUserModification($this->_user ? $this->_user->getId() : 0);
        $new->setDao(null);
        $new->setLocked(null);
        $new->setCreationDate(time());
        $new->setStream($source->getStream());
        $new->save();

        // add to store
        $this->_copyRecursiveIds[] = $new->getId();

        foreach ($source->getChildren() as $child) {
            $this->copyRecursive($new, $child, false);
        }

        if ($target instanceof Asset\Folder) {
            $this->updateChildren($target, $new);
        }

        // triggers actions after the complete asset cloning
        $event = new AssetEvent($new, [
            'base_element' => $source, // the element used to make a copy
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, AssetEvents::POST_COPY);

        return $new;
    }

    /**
     * @return Asset|Folder copied asset
     *
     * @throws Exception
     */
    public function copyAsChild(Asset $target, Asset $source): Asset|Folder
    {
        $source->getProperties();

        // triggers actions before asset cloning
        $event = new AssetEvent($source, [
            'target_element' => $target,
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, AssetEvents::PRE_COPY);
        $target = $event->getArgument('target_element');

        /** @var Asset $new */
        $new = Element\Service::cloneMe($source);
        $new->setId(null);

        if ($new instanceof Asset\Folder) {
            $new->setChildren(null);
        }
        $new->setFilename(Element\Service::getSafeCopyName($new->getFilename(), $target));
        $new->setParentId($target->getId());
        $new->setUserOwner($this->_user ? $this->_user->getId() : 0);
        $new->setUserModification($this->_user ? $this->_user->getId() : 0);
        $new->setDao(null);
        $new->setLocked(null);
        $new->setCreationDate(time());
        $new->setStream($source->getStream());
        $new->save();

        if ($target instanceof Asset\Folder) {
            $this->updateChildren($target, $new);
        }

        // triggers actions after the complete asset cloning
        $event = new AssetEvent($new, [
            'base_element' => $source, // the element used to make a copy
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, AssetEvents::POST_COPY);

        return $new;
    }

    /**
     * @throws Exception
     */
    public function copyContents(Asset $target, Asset $source): Asset
    {
        // check if the type is the same
        if (get_class($source) != get_class($target)) {
            throw new Exception('Source and target have to be the same type');
        }

        // triggers actions before asset cloning
        $event = new AssetEvent($source, [
            'target_element' => $target,
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, AssetEvents::PRE_COPY);
        $target = $event->getArgument('target_element');

        if (!$source instanceof Asset\Folder) {
            $target->setStream($source->getStream());
            $target->setCustomSettings($source->getCustomSettings());
        }

        $target->setUserModification($this->_user ? $this->_user->getId() : 0);
        $target->setProperties(self::cloneProperties($source->getProperties()));
        $target->save();

        return $target;
    }

    public static function pathExists(string $path, ?string $type = null): bool
    {
        if (!$path) {
            return false;
        }

        $path = Element\Service::correctPath($path);

        try {
            $asset = new Asset();

            if (self::isValidPath($path, 'asset')) {
                Element\Service::getByPathWithNfcFallback(
                    fn (string $candidate) => $asset->getDao()->getByPath($candidate),
                    $path
                );

                return true;
            }
        } catch (Exception $e) {
        }

        return false;
    }

    /**
     * @internal
     */
    public static function loadAllFields(Element\ElementInterface $element): Element\ElementInterface
    {
        $element->getProperties();

        return $element;
    }

    /**
     * Rewrites id from source to target, $rewriteConfig contains
     * array(
     *  "document" => array(
     *      SOURCE_ID => TARGET_ID,
     *      SOURCE_ID => TARGET_ID
     *  ),
     *  "object" => array(...),
     *  "asset" => array(...)
     * )
     *
     * @internal
     */
    public static function rewriteIds(Asset $asset, array $rewriteConfig): Asset
    {
        // rewriting properties
        $properties = $asset->getProperties();
        foreach ($properties as &$property) {
            $property->rewriteIds($rewriteConfig);
        }
        $asset->setProperties($properties);

        // rewriting metadata relations (e.g. "asset", "document" or "object" metadata fields)
        if ($asset->getHasMetaData()) {
            $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');
            $metadata = $asset->getMetadata(null, null, false, true);

            foreach ($metadata as &$item) {
                try {
                    /** @var Data $instance */
                    $instance = $loader->build($item['type']);
                } catch (UnsupportedException $e) {
                    continue;
                }

                if ($instance instanceof IdRewriterInterface) {
                    $item['data'] = $instance->rewriteIds($item['data'], $rewriteConfig, $item);
                }
            }

            $asset->setMetadataRaw($metadata);
        }

        return $asset;
    }

    /**
     * @internal
     */
    public static function minimizeMetadata(array $metadata, string $mode): array
    {
        $result = [];
        foreach ($metadata as $item) {
            $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');

            try {
                /** @var Data $instance */
                $instance = $loader->build($item['type']);

                if ($mode == 'grid') {
                    $transformedData = $instance->getDataFromListfolderGrid($item['data'] ?? null, $item);
                } else {
                    $transformedData = $instance->getDataFromEditMode($item['data'] ?? null, $item);
                }

                $item['data'] = $transformedData;
            } catch (UnsupportedException $e) {
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @internal
     */
    public static function expandMetadataForEditmode(array $metadata): array
    {
        $result = [];
        foreach ($metadata as $item) {
            $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');
            $transformedData = $item['data'];

            try {
                /** @var Data $instance */
                $instance = $loader->build($item['type']);
                $transformedData = $instance->getDataForEditMode($item['data'], $item);
            } catch (UnsupportedException $e) {
            }

            $item['data'] = $transformedData;
            //get the config from an predefined property-set (eg. select)
            $predefined = Model\Metadata\Predefined::getByName($item['name']);
            if ($predefined && $predefined->getType() == $item['type'] && $predefined->getConfig()) {
                $item['config'] = $predefined->getConfig();
            }

            $key = $item['name'] . '~' . $item['language'];
            $result[$key] = $item;
        }

        return $result;
    }

    public static function getUniqueKey(ElementInterface $element, int $nr = 0): string
    {
        $list = new Listing();
        $key = Element\Service::getValidKey($element->getKey(), 'asset');
        if (!$key) {
            throw new Exception('No item key set.');
        }
        if ($nr) {
            if ($element->getType() == 'folder') {
                $key = $key . '_' . $nr;
            } else {
                $keypart = substr($key, 0, strrpos($key, '.'));
                $extension = str_replace($keypart, '', $key);
                $key = $keypart . '_' . $nr . $extension;
            }
        }

        $parent = $element->getParent();
        if (!$parent) {
            throw new Exception('You have to set a parent folder to determine a unique Key');
        }

        if (!$element->getId()) {
            $list->setCondition('parentId = ? AND `filename` = ? ', [$parent->getId(), $key]);
        } else {
            $list->setCondition('parentId = ? AND `filename` = ? AND id != ? ', [$parent->getId(), $key, $element->getId()]);
        }
        $check = $list->loadIdList();
        if (!empty($check)) {
            $nr++;
            $key = self::getUniqueKey($element, $nr);
        }

        return $key;
    }

    /**
     * @throws Exception
     */
    public static function getImageThumbnailByArrayConfig(array $config): null|ThumbnailInterface|Asset\Video\ImageThumbnailInterface|Asset\Document\ImageThumbnailInterface|array
    {
        $asset = Asset::getById($config['asset_id']);

        if (!$asset) {
            return null;
        }

        $config['file_extension'] ??= strtolower(pathinfo($config['filename'], PATHINFO_EXTENSION));

        $prefix = preg_replace('@^cache-buster\-[\d]+\/@', '', $config['prefix']);
        $prefix = preg_replace('@' . $asset->getId() . '/$@', '', $prefix);
        if (ltrim($asset->getPath(), '/') === ltrim($prefix, '/')) {
            // just check if the thumbnail exists -> throws exception otherwise
            $thumbnailConfigClass = 'Pimcore\\Model\\Asset\\' . ucfirst($config['type']) . '\\Thumbnail\Config';
            $thumbnailConfig = $thumbnailConfigClass::getByName($config['thumbnail_name']);

            if (!$thumbnailConfig) {
                // check if there's an item in the TmpStore
                // remove an eventually existing cache-buster prefix first (eg. when using with a CDN)
                $pathInfo = preg_replace('@^cache-buster\-[\d]+/@', '', $config['prefix']) . $config['thumbnail_name'] . '/' . $config['filename'];
                $deferredConfigId = 'thumb_' . $config['asset_id'] . '__' . md5(urldecode($pathInfo));

                if ($thumbnailConfigItem = TmpStore::get($deferredConfigId)) {
                    $thumbnailConfig = $thumbnailConfigItem->getData();
                    // the dynamic config get's deleted out of the TmpStore in the Processor after the thumbnail
                    // file was generated, to avoid race conditions and other unintended behavior

                    if (!$thumbnailConfig instanceof $thumbnailConfigClass) {
                        throw new Exception('Deferred thumbnail config file doesn\'t contain a valid '.$thumbnailConfigClass.' object');
                    }
                } elseif (Config::getSystemConfiguration()['assets'][$config['type']]['thumbnails']['status_cache'] ?? false) {
                    // Delete Thumbnail Name from Cache so the next call can generate a new TmpStore entry
                    // because otherwise it's getting directly delivered from the cache by Processor:process()
                    // without having the actual thumbnail file on the storage
                    $asset->getDao()->deleteFromThumbnailCache($config['thumbnail_name']);
                }
            }

            if (!$thumbnailConfig) {
                return null;
            }

            if ($config['type'] === 'image' && ThumbnailConfig::isAutoFormat($thumbnailConfig->getFormat())) {
                $formatOverride = $config['file_extension'];
                if (in_array($config['file_extension'], ['jpg', 'jpeg'])) {
                    $formatOverride = 'pjpeg';
                }
                $thumbnailConfig->setFormat($formatOverride);
            }

            if ($asset instanceof Asset\Video) {
                if ($config['type'] === 'video') {
                    //for video thumbnails of videos, it returns an array
                    return $asset->getThumbnail($config['thumbnail_name'], [$config['file_extension']]);
                } else {
                    $time = 1;
                    if (preg_match("|~\-~time\-(\d+)(ms)?(?:@[0-9.]+x)?\.|", $config['filename'], $matchesThumbs)) {
                        // a position in milliseconds is only emitted for the preview position stored on the video, so
                        // that one is used (null) instead of generating an image for any position in the request
                        $time = isset($matchesThumbs[2]) ? null : (int)$matchesThumbs[1];
                    }

                    return $asset->getImageThumbnail($thumbnailConfig, $time);
                }
            } elseif ($asset instanceof Asset\Document) {
                $page = 1;
                if (preg_match("|~\-~page\-(\d+)(@[0-9.]+x)?\.|", $config['filename'], $matchesThumbs)) {
                    $page = (int)$matchesThumbs[1];
                }

                $thumbnailConfig->setName(preg_replace("/\-[\d]+/", '', $thumbnailConfig->getName()));
                $thumbnailConfig->setName(str_replace('document_', '', $thumbnailConfig->getName()));

                return $asset->getImageThumbnail($thumbnailConfig, $page);
            } elseif ($asset instanceof Asset\Image) {
                // Throw exception if the requested thumbnail format is disabled from the config
                $thumbnailFormats = ThumbnailConfig::getAutoFormats();
                if (!in_array($config['file_extension'], ['jpg', 'jpeg'])) {
                    if (empty($thumbnailFormats)) {
                        throw new NotFoundHttpException('Requested thumbnail format is disabled');
                    }
                    foreach ($thumbnailFormats as $autoFormat => $autoFormatConfig) {
                        if ($config['file_extension'] == $autoFormat && !$autoFormatConfig['enabled']) {
                            throw new NotFoundHttpException('Requested thumbnail format is disabled');
                        }
                    }

                    if (!empty($thumbnailFormats[$config['file_extension']]['quality'] ?? null)) {
                        $thumbnailConfig->setQuality($thumbnailFormats[$config['file_extension']]['quality']);
                    }
                }

                //check if high res image is called

                if (!preg_match("@([^\@]+)(\@[0-9.]+x)?\.?([^\.]+)?\.([a-zA-Z]{2,5})@", $config['filename'], $matches)) {
                    return null;
                }

                if ($matches[2]) {
                    $highResFactor = (float)str_replace(['@', 'x'], '', $matches[2]);
                    $thumbnailConfig->setHighResolution($highResFactor);
                }

                // check if a media query thumbnail was requested
                if (preg_match("#~\-~media\-\-(.*)\-\-query#", $matches[1], $mediaQueryResult)) {
                    $thumbnailConfig->selectMedia($mediaQueryResult[1]);
                }

                return $asset->getThumbnail($thumbnailConfig);
            }
        }

        return null;
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     */
    public static function getStreamedResponseFromImageThumbnail(
        ThumbnailInterface|Asset\Video\ImageThumbnailInterface|Asset\Document\ImageThumbnailInterface|array $thumbnail,
        array $config
    ): ?StreamedResponse {
        $thumbnailStream = null;

        $storage = Storage::get('thumbnail');
        $config['file_extension'] ??= strtolower(pathinfo($config['filename'], PATHINFO_EXTENSION));

        if ($config['type'] === 'image') {
            $pathReference = $thumbnail->getPathReference();

            if (($pathReference['type'] ?? '') === 'error') {
                // failed generations have no stream to deliver; the metadata/copy operations
                // below would fail on the storage for the placeholder path reference
                return null;
            }

            $thumbnailStream = $thumbnail->getStream();
            if ($thumbnailStream === null) {
                return null;
            }

            $mime = $thumbnail->getMimeType();
            $fileSize = $thumbnail->getFileSize();
            $servedPath = (string) ($pathReference['src'] ?? '');
            $actualFileExtension = pathinfo($pathReference['src'], PATHINFO_EXTENSION);

            if ($actualFileExtension !== $config['file_extension']
                && ($pathReference['type'] ?? '') === 'thumbnail'
                && in_array(
                    strtolower((string) $config['file_extension']),
                    Config::getSystemConfiguration('assets')['thumbnails']['allowed_formats'],
                    true
                )
            ) {
                // create a copy/symlink to the file with the original file extension
                // this can be e.g. the case when the thumbnail is called as foo.png but the thumbnail config
                // is set to auto-optimized format so the resulting thumbnail can be jpeg
                //
                // only a generated thumbnail (type === 'thumbnail') may be mirrored; e.g. a pass-through
                // path reference (type === 'asset') points directly at the original asset's bytes and
                // must never be copied into thumbnail storage under a caller-chosen extension. Any other
                // or missing type is rejected, and the requested extension must be an allowed format
                $requestedFile = preg_replace(
                    '/\.' . preg_quote($actualFileExtension, '/') . '$/',
                    '.' . strtolower((string) $config['file_extension']),
                    $pathReference['src']
                );

                //Only copy the file if not exists yet
                if (!$storage->fileExists($requestedFile)) {
                    $storage->writeStream($requestedFile, $thumbnailStream);
                }

                //Stream can be closed by writeStream and needs to be reloaded.
                $thumbnailStream = $storage->readStream($requestedFile);
            }
        } elseif ($config['type'] === 'video') {
            $storagePath = urldecode($thumbnail['formats'][$config['file_extension']]);

            if ($storage->fileExists($storagePath)) {
                $thumbnailStream = $storage->readStream($storagePath);
            }
            $mime = $storage->mimeType($storagePath);
            $fileSize = $storage->fileSize($storagePath);
            $servedPath = $storagePath;
        } else {
            throw new Exception('Cannot determine mime type and file size of ' . $config['type'] . ' thumbnail, see logs for details.');
        }
        // set appropriate caching headers
        // see also: https://github.com/pimcore/pimcore/blob/1931860f0aea27de57e79313b2eb212dcf69ef13/.htaccess#L86-L86
        $lifetime = \Pimcore\Config::getSystemConfiguration('assets')['thumbnails']['cache_lifetime'];

        $headers = [
            'Cache-Control' => 'public, max-age=' . $lifetime,
            'Expires' => date('D, d M Y H:i:s T', time() + $lifetime),
            'Content-Type' => $mime,
            'Content-Length' => $fileSize,
        ];

        $headers = self::addThumbnailSecurityHeaders(
            $headers,
            $mime,
            [$servedPath, (string) ($config['filename'] ?? '')]
        );

        $headers[AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER] = true;

        if ($thumbnailStream) {
            return new StreamedResponse(function () use ($thumbnailStream) {
                fpassthru($thumbnailStream);
            }, 200, $headers);
        }

        return $thumbnailStream;
    }

    /**
     * @throws Exception
     */
    public static function getStreamedResponseByUri(string $uri): ?StreamedResponse
    {
        $config = self::extractThumbnailInfoFromUri($uri);

        if ($config) {
            try {
                return self::getStreamedResponseForThumbnail($config, $uri);
            } catch (FilesystemException|ThumbnailGenerationFailedException $e) {
                // the thumbnail storage could not serve the file although the thumbnail itself
                // resolved - a permission or I/O problem, a briefly unavailable remote adapter, or
                // the file disappearing between two storage calls. This helper is public API for
                // custom asset delivery and documented as returning ?StreamedResponse, so the
                // failure must not escape to the calling project code.
                // Logged as an error rather than debug: a plain cache miss is already absorbed by
                // getStreamedResponseForThumbnail(), so everything arriving here is a real fault.
                // A failed generation is no different for the caller: the distinction is only
                // relevant for the internal delivery through the thumbnail route.
                Logger::error('Could not stream thumbnail for ' . $uri . ': ' . $e->getMessage());

                return null;
            }
        }

        return null;
    }

    /**
     * @internal
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws ThumbnailGenerationFailedException if the thumbnail could not be generated
     * @throws UnableToReadFile if the direct delivery of an existing thumbnail file fails
     */
    public static function getStreamedResponseForThumbnail(array $config, string $uri, ?FilesystemOperator $storage = null): ?StreamedResponse
    {
        $storage ??= Storage::get('thumbnail');

        // Pimcore emits thumbnail paths with literal slashes, an encoded one is another spelling of the path
        if (preg_match('/%2f/i', $uri) === 1) {
            Logger::debug('Rejected thumbnail request path with an encoded slash ' . $uri);

            return null;
        }

        $prefix = \Pimcore\Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail'];

        // Pimcore emits the path behind the prefix encoded per segment (urlencode_ignore_slash()). Any other
        // spelling that decodes to the same path (`+` for a space, encoded unreserved characters such as `%2D`
        // or `%65`) is rejected, so web server rules written for the emitted spelling cannot be bypassed.
        $encodedPath = $uri;
        if ($prefix && str_starts_with($encodedPath, $prefix)) {
            $encodedPath = substr($encodedPath, strlen($prefix));
        }
        if (urlencode_ignore_slash(rawurldecode($encodedPath)) !== $encodedPath) {
            Logger::debug('Rejected thumbnail request path not spelled the way Pimcore emits it ' . $uri);

            return null;
        }

        $storagePath = urldecode($uri);

        if ($prefix) {
            $storagePath = preg_replace('/^' . preg_quote($prefix, '/') . '/', '', $storagePath);
        }

        // Defence in depth: a canonical thumbnail path never contains NUL bytes, dot segments, backslashes
        // or empty segments. Such paths are rejected before the storage is touched and must not fall back
        // to thumbnail generation either, so the caller answers with its usual not-found handling.
        if (!self::isSafeThumbnailStoragePath($storagePath)) {
            Logger::debug('Rejected non-canonical thumbnail storage path ' . $storagePath);

            return null;
        }

        // Attempt to stream the cached thumbnail directly. On remote storage adapters (e.g. S3),
        // this avoids the extra HEAD request that a preceding fileExists() check would issue.
        // Paths without a filename component are skipped: unlike fileExists(), the local adapter's
        // readStream() opens directories successfully, so the storage root would be streamed
        // instead of falling back to thumbnail generation.
        $stream = null;
        if ($storagePath !== '' && !str_ends_with($storagePath, '/')) {
            try {
                $stream = $storage->readStream($storagePath);
            } catch (UnableToReadFile $e) {
                if (self::fileStillExists($storage, $storagePath)) {
                    // Reading failed although the file is still there (permission, I/O or backend
                    // availability problems). Regenerating would mask a storage fault as a cache
                    // miss - and on a broken storage it would do so for every request - so the
                    // original failure is surfaced instead.
                    throw $e;
                }

                // The file is genuinely gone: a cache miss on first delivery, or a thumbnail
                // deleted concurrently. Fall through to the regular resolution below, which
                // regenerates it or ends in a not-found response.
                Logger::debug('Could not stream cached thumbnail ' . $storagePath . ': ' . $e->getMessage());
                $stream = null;
            }
        }

        // the request URI is user input: a cached thumbnail is only delivered via the canonical path of the
        // asset it belongs to, any other spelling of the same storage file is not served
        if ($stream !== null && !self::isCanonicalThumbnailStoragePath($config, $storagePath)) {
            Logger::debug('Rejected thumbnail storage path not matching its asset ' . $storagePath);
            fclose($stream);

            return null;
        }

        if ($stream !== null) {
            $lifetime = \Pimcore\Config::getSystemConfiguration('assets')['thumbnails']['cache_lifetime'];
            $fileSize = $storage->fileSize($storagePath);
            $mime = $storage->mimeType($storagePath);

            // what was read from the stream to register the thumbnail is sent before the rest of it
            $head = self::addThumbnailOnStorageToStatusCache($config, $storagePath, $stream, $fileSize);

            return new StreamedResponse(function () use ($stream, $head) {
                echo $head;
                fpassthru($stream);
            }, 200, self::addThumbnailSecurityHeaders([
                'Cache-Control' => 'public, max-age=' . $lifetime,
                'Expires' => date('D, d M Y H:i:s T', time() + $lifetime),
                'Content-Type' => $mime,
                'Content-Length' => $fileSize,
                AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER => true,
            ], $mime, [$storagePath]));
        }

        // a request path that names a thumbnail folder has to be the canonical one of the asset (a leading
        // cache-buster is allowed), otherwise it is not served or generated either
        if (str_contains($storagePath, '-thumb__')) {
            $withoutCacheBuster = (string) preg_replace('@^/?cache-buster-\d+/@', '', $storagePath, 1);
            if (!self::isCanonicalThumbnailStoragePath($config, $withoutCacheBuster)) {
                Logger::debug('Rejected thumbnail storage path not matching its asset ' . $storagePath);

                return null;
            }
        }

        $thumbnail = Asset\Service::getImageThumbnailByArrayConfig($config);
        if ($thumbnail) {
            if (!is_array($thumbnail) && ($thumbnail->getPathReference()['type'] ?? '') === 'error') {
                // distinguish failed generations from missing thumbnails (null), so the
                // caller can respond with a placeholder instead of a not-found response
                throw new ThumbnailGenerationFailedException('Unable to generate ' . $config['type'] . ' thumbnail for ' . $config['filename'] . ', see logs for details.');
            }

            return Asset\Service::getStreamedResponseFromImageThumbnail($thumbnail, $config);
        }

        if (self::isFailedVideoThumbnail($config)) {
            // Video::getThumbnail() keeps its nullable contract and reports a failed conversion as
            // null, the same as a thumbnail that cannot be resolved - tell the two apart here
            throw new ThumbnailGenerationFailedException('Unable to generate ' . $config['type'] . ' thumbnail for ' . $config['filename'] . ', see logs for details.');
        }

        return null;
    }

    /**
     * whether the requested video thumbnail exists as a configuration but could not be processed.
     * For an existing configuration Video::getThumbnail() only returns null when the processing
     * threw: a persisted conversion error, a missing video adapter or a failed dispatch of the conversion
     */
    private static function isFailedVideoThumbnail(array $config): bool
    {
        if ($config['type'] !== 'video') {
            return false;
        }

        return Asset::getById($config['asset_id']) instanceof Asset\Video
            && Asset\Video\Thumbnail\Config::getByName($config['thumbnail_name']) !== null;
    }

    /**
     * whether the file still exists on the storage after a failed read,
     * treating an indeterminate result as existing (storage-side problem)
     */
    private static function fileStillExists(FilesystemOperator $storage, string $storagePath): bool
    {
        try {
            return $storage->fileExists($storagePath);
        } catch (FilesystemException) {
            return true;
        }
    }

    /**
     * Adds the headers that keep a delivered thumbnail from being interpreted as an active document.
     * Every response gets nosniff; responses whose content can carry scripts (SVG, XML, HTML) also get a
     * restrictive Content-Security-Policy. The policy only applies when the file is opened as a document,
     * embedding it via <img> or CSS is not affected.
     *
     * @param array<string, mixed> $headers
     * @param string[] $paths
     *
     * @return array<string, mixed>
     */
    private static function addThumbnailSecurityHeaders(array $headers, ?string $mime, array $paths): array
    {
        $headers['X-Content-Type-Options'] = 'nosniff';

        $isScriptable = $mime !== null && preg_match('/svg|xml|html/i', $mime) === 1;
        if (!$isScriptable) {
            foreach ($paths as $path) {
                if (preg_match('/\.svgz?$/i', $path) === 1) {
                    $isScriptable = true;

                    break;
                }
            }
        }

        if ($isScriptable) {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; "
                . 'font-src data:; sandbox';
        }

        return $headers;
    }

    private static function isSafeThumbnailStoragePath(string $storagePath): bool
    {
        if (str_contains($storagePath, "\0")) {
            return false;
        }

        // the storage treats a backslash as a separator and drops empty segments, so both would let
        // another spelling of a path reach the same file
        if (str_contains($storagePath, '\\') || str_contains($storagePath, '//')) {
            return false;
        }

        foreach (preg_split('#[/\\\\]#', $storagePath) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks that the storage path is the one the thumbnail of the asset in $config is stored under.
     */
    private static function isCanonicalThumbnailStoragePath(array $config, string $storagePath): bool
    {
        try {
            $asset = Asset::getById((int) ($config['asset_id'] ?? 0));
        } catch (Exception $e) {
            Logger::warning('Could not load the asset of the thumbnail ' . $storagePath . ': ' . $e->getMessage());

            return false;
        }

        if (!$asset instanceof Asset) {
            return false;
        }

        return ltrim($storagePath, '/') === self::getExpectedThumbnailStoragePath($asset, $config, $storagePath);
    }

    /**
     * Builds the storage path of a thumbnail the way the thumbnail processors do, without leading slash and
     * with duplicate slashes collapsed (the video processor does not trim the trailing slash of the asset path).
     */
    private static function getExpectedThumbnailStoragePath(Asset $asset, array $config, string $storagePath): string
    {
        $expected = $asset->getRealPath() . '/' . $asset->getId() . '/' . ($config['type'] ?? '') . '-thumb__'
            . $asset->getId() . '__' . ($config['thumbnail_name'] ?? '') . '/' . basename($storagePath);

        return ltrim((string) preg_replace('#/{2,}#', '/', $expected), '/');
    }

    /**
     * With the status cache enabled, a deferred thumbnail is only treated as existing when it has a row in
     * assets_image_thumbnail_cache, otherwise it is rendered with the deferred URL (and never with the
     * frontend_prefixes.thumbnail one). A thumbnail that is already on the storage but unknown to the status
     * cache (generated before it was enabled, copied from another environment, ...) would stay that way
     * forever, as delivering it does not touch the cache. So the row is added here.
     *
     * The dimensions are read from the beginning of the delivered stream, no additional storage access is needed.
     * A thumbnail whose dimensions cannot be read that way is delivered as before and stays unregistered.
     *
     * @param resource $stream
     *
     * @return string the bytes that were read from the stream, they still have to be sent to the client
     */
    private static function addThumbnailOnStorageToStatusCache(array $config, string $storagePath, $stream, int $fileSize): string
    {
        if ($config['type'] !== 'image'
            || !Config::getSystemConfiguration('assets')['image']['thumbnails']['status_cache']) {
            return '';
        }

        $filename = basename($storagePath);

        try {
            $asset = Asset::getById($config['asset_id']);
            if (!$asset instanceof Asset\Image || $asset->getDao()->getCachedThumbnail($config['thumbnail_name'], $filename) !== null) {
                return '';
            }
        } catch (Exception $e) {
            // registering the thumbnail is best effort, a thumbnail that can be read from the storage is delivered anyway
            Logger::warning('Could not check the status cache for the thumbnail ' . $storagePath . ': ' . $e->getMessage());

            return '';
        }

        // the thumbnail must belong to the asset it is registered for, the request URI is user input
        if (ltrim($storagePath, '/') !== self::getExpectedThumbnailStoragePath($asset, $config, $storagePath)) {
            return '';
        }

        $head = (string) stream_get_contents($stream, self::STATUS_CACHE_HEAD_BYTES);
        $dimensions = $head !== '' ? @getimagesizefromstring($head) : false;
        if (!$dimensions || $dimensions[0] < 1 || $dimensions[1] < 1) {
            return $head;
        }

        try {
            $asset->getDao()->addToThumbnailCache($config['thumbnail_name'], $filename, $fileSize, $dimensions[0], $dimensions[1]);
        } catch (Exception $e) {
            // the delivery must not fail because the thumbnail could not be registered, the next request tries again
            Logger::warning('Could not add the thumbnail ' . $storagePath . ' to the status cache: ' . $e->getMessage());
        }

        return $head;
    }

    /**
     * @throws Exception
     */
    public static function extractThumbnailInfoFromUri(string $uri): array
    {
        // See `_pimcore_service_thumbnail` in `CoreBundle\config\routing.yaml`

        $regExpression = sprintf('/(%s)(%s)-thumb__(%s)__(%s)\/(%s)/',
            '.*',               // prefix
            'video|image',      // type
            '\d+',              // assetId
            '[a-zA-Z0-9_\-]+',  // thumbnailName
            '.*'                // filename
        );

        if (preg_match($regExpression, $uri, $matches)) {
            return [
                'prefix' => $matches[1],
                'type' => $matches[2],
                'asset_id' => (int) $matches[3],
                'thumbnail_name' => $matches[4],
                'filename' => $matches[5],
            ];
        } else {
            throw new Exception(sprintf('Uri `%s` is not valid and could not be parsed', $uri));
        }
    }
}
