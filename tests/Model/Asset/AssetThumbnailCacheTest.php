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

namespace Pimcore\Tests\Model\Asset;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use Pimcore;
use Pimcore\Bundle\CoreBundle\Controller\PublicServicesController;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Config;
use Pimcore\Db;
use Pimcore\Model\Asset;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use Pimcore\Tool\Storage;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AssetThumbnailCacheTest extends TestCase
{
    protected Asset $testAsset;

    protected string $thumbnailName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testAsset = TestHelper::createImageAsset('', null, true, 'assets/images/image1.jpg');
        $this->assertInstanceOf(Asset\Image::class, $this->testAsset);

        $thumbnailConfig = TestHelper::createThumbnailConfigurationScaleByWidth();
        $this->thumbnailName = $thumbnailConfig->getName();
    }

    public function tearDown(): void
    {
        parent::tearDown();
        TestHelper::clearThumbnailConfigurations();
    }

    protected function needsDb(): bool
    {
        return true;
    }

    public function testThumbnailCache(): void
    {
        $asset = $this->testAsset;
        $thumbnailName = $this->thumbnailName;

        /** @var Asset\Image $asset * */
        $thumbConfig = $asset->getThumbnail($thumbnailName);
        $asset->clearThumbnails(true);

        $thumbnailStorage = Storage::get('thumbnail');
        $this->assertNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));

        //check if thumbnail exists after getting path reference deferred
        $pathReference = $thumbConfig->getPathReference(true);
        $this->assertFalse($thumbnailStorage->fileExists($pathReference['storagePath']));
        $this->assertNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));

        //create thumbnail
        $thumbConfig->getPath(['deferredAllowed' => false]);

        //recheck if thumbnail exists
        $this->assertTrue($thumbnailStorage->fileExists($pathReference['storagePath']));
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));

        //update asset
        $asset->setData(file_get_contents(TestHelper::resolveFilePath('assets/images/image2.jpg')));
        $asset->save();

        //check if cache is cleared
        $this->assertNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));
        $this->assertFalse($thumbnailStorage->fileExists($pathReference['storagePath']));

        //fetch config again as the asset checksum changed
        $thumbConfig = $asset->getThumbnail($thumbnailName);
        $pathReference = $thumbConfig->getPathReference(true);

        //load asset via public service controller
        $controller = new PublicServicesController();
        $subRequest = new Request(attributes: [
            'assetId' => $asset->getId(),
            'thumbnailName' => $thumbnailName,
            'filename' => $thumbConfig->getFilename(),
            'type' => 'image',
            'prefix' => '',
        ]);
        $response = $controller->thumbnailAction($subRequest);
        $response->sendContent(); // calls getStream() in order to generate the thumbnail file

        //check if cache is filled
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));
        $this->assertTrue($thumbnailStorage->fileExists($pathReference['storagePath']));

        //delete just file on file system
        //check if cache cleared - expected to not be cleared
        $thumbnailStorage->delete($pathReference['storagePath']);
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));
        $this->assertFalse($thumbnailStorage->fileExists($pathReference['storagePath']));

        //check via controller
        //check if thumbnail is regenerated and cache is filled
        $subRequest = new Request(attributes: [
            'assetId' => $asset->getId(),
            'thumbnailName' => $thumbnailName,
            'filename' => $thumbConfig->getFilename(),
            'type' => 'image',
            'prefix' => '',
        ]);
        $response = $controller->thumbnailAction($subRequest);
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));
        $this->assertTrue($thumbnailStorage->fileExists($pathReference['storagePath']));

        //delete again from file system
        $thumbnailStorage->delete($pathReference['storagePath']);
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumbConfig->getFilename()));
        $this->assertFalse($thumbnailStorage->fileExists($pathReference['storagePath']));
    }

    public function testThumbnailCacheControlHeaders(): void
    {
        $customLifetime = 3600;

        $assetsConfig = Config::getSystemConfiguration('assets');
        $originalLifetime = $assetsConfig['thumbnails']['cache_lifetime'];
        $assetsConfig['thumbnails']['cache_lifetime'] = $customLifetime;
        Config::setSystemConfiguration($assetsConfig, 'assets');

        try {
            $asset = $this->testAsset;
            $thumbnailName = $this->thumbnailName;

            /** @var Asset\Image $asset */
            $thumbConfig = $asset->getThumbnail($thumbnailName);
            $asset->clearThumbnails(true);

            $thumbnailStorage = Storage::get('thumbnail');

            // Generate the thumbnail so it exists in storage
            $thumbConfig->getPath(['deferredAllowed' => false]);
            $pathReference = $thumbConfig->getPathReference(true);
            $this->assertTrue($thumbnailStorage->fileExists($pathReference['storagePath']));

            $controller = new PublicServicesController();

            // Branch 1: existing file – the storage path is used as the request URI so
            // getStreamedResponseForThumbnail() serves it directly without re-generating.
            $storagePath = $pathReference['storagePath'];
            $existingFileRequest = Request::create($storagePath);
            $existingFileRequest->attributes->set('assetId', $asset->getId());
            $existingFileRequest->attributes->set('thumbnailName', $thumbnailName);
            $existingFileRequest->attributes->set('filename', $thumbConfig->getFilename());
            $existingFileRequest->attributes->set('type', 'image');
            $existingFileRequest->attributes->set('prefix', '');

            $timeBefore = time();
            $response = $controller->thumbnailAction($existingFileRequest);
            $timeAfter = time();

            $this->assertInstanceOf(StreamedResponse::class, $response);
            $this->assertTrue($response->headers->hasCacheControlDirective('public'));
            $this->assertSame($customLifetime, (int) $response->headers->getCacheControlDirective('max-age'));
            $expiresTimestamp = strtotime($response->headers->get('Expires'));
            $this->assertGreaterThanOrEqual($timeBefore + $customLifetime, $expiresTimestamp);
            $this->assertLessThanOrEqual($timeAfter + $customLifetime, $expiresTimestamp);

            // Branch 2: on-demand generation – delete the file so it must be re-generated.
            $thumbnailStorage->delete($storagePath);
            $this->assertFalse($thumbnailStorage->fileExists($storagePath));

            $onDemandRequest = new Request(attributes: [
                'assetId' => $asset->getId(),
                'thumbnailName' => $thumbnailName,
                'filename' => $thumbConfig->getFilename(),
                'type' => 'image',
                'prefix' => '',
            ]);

            $timeBefore2 = time();
            $response2 = $controller->thumbnailAction($onDemandRequest);
            $timeAfter2 = time();

            $this->assertInstanceOf(StreamedResponse::class, $response2);
            $this->assertTrue($response2->headers->hasCacheControlDirective('public'));
            $this->assertSame($customLifetime, (int) $response2->headers->getCacheControlDirective('max-age'));
            $expiresTimestamp2 = strtotime($response2->headers->get('Expires'));
            $this->assertGreaterThanOrEqual($timeBefore2 + $customLifetime, $expiresTimestamp2);
            $this->assertLessThanOrEqual($timeAfter2 + $customLifetime, $expiresTimestamp2);
        } finally {
            $assetsConfig['thumbnails']['cache_lifetime'] = $originalLifetime;
            Config::setSystemConfiguration($assetsConfig, 'assets');
        }
    }

    /**
     * Regression test for the ORIGINAL format: the processor streams the source
     * file to the storage without writing the local temp path, but used to pass
     * that never-written temp path to addThumbnailFileToCache(), so the status
     * cache row was never created and every generation logged an error.
     */
    public function testOriginalFormatThumbnailWritesStatusCache(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;

        $thumbConfig = TestHelper::createThumbnailConfigurationOriginalFormat();
        $thumbnailName = $thumbConfig->getName();

        $thumb = $asset->getThumbnail($thumbnailName);
        $asset->clearThumbnails(true);
        $this->assertNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumb->getFilename()));

        //create thumbnail
        $thumb->getPath(['deferredAllowed' => false]);

        $this->assertTrue(Storage::get('thumbnail')->fileExists($thumb->getPathReference(true)['storagePath']));
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $thumb->getFilename()));

        //ORIGINAL is a passthrough of the source file, so the cached dimensions
        //and file size must be those of the source
        $cacheRow = Db::get()->fetchAssociative(
            'SELECT filesize, width, height FROM assets_image_thumbnail_cache WHERE cid = ? AND name = ? AND filename = ?',
            [$asset->getId(), $thumbnailName, $thumb->getFilename()]
        );
        $this->assertNotFalse($cacheRow);
        $this->assertSame($asset->getFileSize(), (int) $cacheRow['filesize']);
        $this->assertSame($asset->getWidth(), (int) $cacheRow['width']);
        $this->assertSame($asset->getHeight(), (int) $cacheRow['height']);
    }

    /**
     * Regression test for #18317: thumbnails generated by Pimcore 12.3.0-12.3.11
     * for configs without a crop box live under a hash that included the (false)
     * crop box flag. After the hash fix they must be reused - file AND status
     * cache row moved to the current name - instead of being regenerated.
     */
    public function testCropBoxCompatThumbnailIsMigratedNotRegenerated(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        $thumbnailName = $this->thumbnailName;

        $thumb = $asset->getThumbnail($thumbnailName);
        $asset->clearThumbnails(true);

        $storage = Storage::get('thumbnail');
        $config = $thumb->getConfig();
        $this->assertFalse($config->isUseCropBox());

        // generate the thumbnail under the current (fixed) hash
        $thumb->getPath(['deferredAllowed' => false]);
        $storagePath = $thumb->getPathReference(true)['storagePath'];
        $filename = $thumb->getFilename();
        $this->assertTrue($storage->fileExists($storagePath));
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $filename));

        // simulate the 12.3.0-12.3.11 on-disk state: same file and cache row, but
        // under the hash that always included the crop box flag
        $currentHash = $config->getHash([$asset->getChecksum()]);
        $compatHash = $config->getCropBoxCompatHash([$asset->getChecksum()]);
        $this->assertNotSame($currentHash, $compatHash);

        $compatFilename = str_replace('.' . $currentHash . '.', '.' . $compatHash . '.', $filename);
        $compatStoragePath = str_replace('.' . $currentHash . '.', '.' . $compatHash . '.', $storagePath);

        $storage->move($storagePath, $compatStoragePath);
        $asset->getDao()->moveThumbnailCache($thumbnailName, $filename, $compatFilename);

        // precondition: nothing under the current name, everything under the old one
        $this->assertFalse($storage->fileExists($storagePath));
        $this->assertNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $filename));
        $this->assertTrue($storage->fileExists($compatStoragePath));
        $compatModificationDate = $asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $compatFilename);
        $this->assertNotNull($compatModificationDate);

        // request the thumbnail again - the fallback must adopt the old file
        $asset->getThumbnail($thumbnailName)->getPath(['deferredAllowed' => false]);

        // the old file and cache row are gone, the current ones are restored ...
        $this->assertTrue($storage->fileExists($storagePath));
        $this->assertFalse($storage->fileExists($compatStoragePath));
        $this->assertNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $compatFilename));

        // ... and the modification date is preserved, proving the file was moved
        // and the cache row migrated rather than the thumbnail regenerated
        $this->assertSame(
            $compatModificationDate,
            $asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $filename),
        );
    }

    /**
     * A cached thumbnail is streamed straight from storage. The existence check that used to
     * precede readStream() is gone, so remote adapters no longer pay for an extra HEAD request
     * on every delivery.
     */
    public function testDeliveringACachedThumbnailDoesNotCheckFileExistence(): void
    {
        $asset = $this->testAsset;
        $thumbnailName = $this->thumbnailName;

        /** @var Asset\Image $asset */
        $thumbConfig = $asset->getThumbnail($thumbnailName);
        $asset->clearThumbnails(true);

        // generate the thumbnail so the delivery below is a cache hit
        $thumbConfig->getPath(['deferredAllowed' => false]);
        $pathReference = $thumbConfig->getPathReference(true);
        $storagePath = $pathReference['storagePath'];

        $contents = 'cached-thumbnail-contents';
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects($this->never())->method('fileExists');
        $storage->method('readStream')->willReturn($stream);
        $storage->method('mimeType')->willReturn('image/jpeg');
        $storage->method('fileSize')->willReturn(strlen($contents));

        $response = $this->withThumbnailStorage(
            $storage,
            fn () => Asset\Service::getStreamedResponseForThumbnail(
                $this->buildThumbnailConfig($asset, $thumbConfig->getFilename()),
                $storagePath,
            ),
        );

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame((string) strlen($contents), $response->headers->get('Content-Length'));
    }

    /**
     * A request URI that denotes a directory rather than a file must fall back to thumbnail
     * generation. readStream() cannot be used to rule this out: the local adapter opens
     * directories successfully, so without an explicit guard the storage root would be streamed
     * and the subsequent mimeType() call would throw.
     */
    public function testDirectoryShapedUriFallsBackToThumbnailGeneration(): void
    {
        $asset = $this->testAsset;
        $thumbnailName = $this->thumbnailName;

        /** @var Asset\Image $asset */
        $thumbConfig = $asset->getThumbnail($thumbnailName);
        $asset->clearThumbnails(true);

        $thumbnailStorage = Storage::get('thumbnail');
        $pathReference = $thumbConfig->getPathReference(true);
        $storagePath = $pathReference['storagePath'];
        $config = $this->buildThumbnailConfig($asset, $thumbConfig->getFilename());

        // '/' is what PublicServicesController passes when the request carries no REQUEST_URI,
        // and it normalizes to the root of the thumbnail storage
        foreach (['/', '/directory-shaped-path/'] as $uri) {
            if ($thumbnailStorage->fileExists($storagePath)) {
                $thumbnailStorage->delete($storagePath);
            }

            $response = Asset\Service::getStreamedResponseForThumbnail($config, $uri);

            $this->assertInstanceOf(
                StreamedResponse::class,
                $response,
                sprintf('URI "%s" should fall back to thumbnail generation.', $uri),
            );

            ob_start();
            $response->sendContent();
            ob_end_clean();

            $this->assertTrue(
                $thumbnailStorage->fileExists($storagePath),
                sprintf('URI "%s" should have re-generated the thumbnail.', $uri),
            );
        }
    }

    /**
     * A thumbnail that already lies on the storage but has no status cache row (generated before
     * the status cache was enabled, copied over from another environment, ...) is rendered as
     * "deferred" and therefore never gets the frontend_prefixes.thumbnail URL. Delivering it has
     * to register it, so that the next render treats it like a freshly generated thumbnail.
     */
    public function testDeliveringAThumbnailAlreadyOnStorageAddsTheMissingStatusCacheRow(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        $thumbnailName = $this->thumbnailName;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();

        $storage = Storage::get('thumbnail');
        $contents = $storage->read($storagePath);
        $this->assertSame('deferred', $asset->getThumbnail($thumbnailName)->getPathReference(true)['type']);

        $response = (new PublicServicesController())->thumbnailAction($this->buildThumbnailRequest($asset, $filename, $storagePath));
        $this->assertInstanceOf(StreamedResponse::class, $response);

        ob_start();
        $response->sendContent();
        $delivered = ob_get_clean();

        // the bytes are delivered unchanged ...
        $this->assertSame($contents, $delivered);

        // ... and the dimensions and size are those of the delivered file
        $cacheRow = $asset->getDao()->getCachedThumbnail($thumbnailName, $filename);
        $this->assertNotNull($cacheRow);
        $imageSize = getimagesizefromstring($contents);
        $this->assertSame($imageSize[0], (int) $cacheRow['width']);
        $this->assertSame($imageSize[1], (int) $cacheRow['height']);
        $this->assertSame(strlen($contents), (int) $cacheRow['filesize']);

        // the next render is a regular thumbnail, not a deferred one
        $this->assertSame('thumbnail', $asset->getThumbnail($thumbnailName)->getPathReference(true)['type']);
    }

    public function testDeliveringAThumbnailAlreadyOnStorageDoesNotAddAStatusCacheRowWhenTheStatusCacheIsDisabled(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();

        $assetsConfig = Config::getSystemConfiguration('assets');
        $disabledConfig = $assetsConfig;
        $disabledConfig['image']['thumbnails']['status_cache'] = false;
        Config::setSystemConfiguration($disabledConfig, 'assets');

        try {
            $response = (new PublicServicesController())->thumbnailAction($this->buildThumbnailRequest($asset, $filename, $storagePath));
            ob_start();
            $response->sendContent();
            ob_end_clean();
        } finally {
            Config::setSystemConfiguration($assetsConfig, 'assets');
        }

        $this->assertNull($asset->getDao()->getCachedThumbnail($this->thumbnailName, $filename));
    }

    /**
     * The status cache row is derived from the request URI, so a URI that points at the
     * thumbnail of another asset must not create a row for the asset named in the route.
     */
    public function testDeliveringAThumbnailOfAnotherAssetDoesNotAddAStatusCacheRow(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();

        $otherAsset = TestHelper::createImageAsset('', null, true, 'assets/images/image2.jpg');
        $otherFilename = 'other-' . basename($storagePath);

        try {
            (new PublicServicesController())->thumbnailAction($this->buildThumbnailRequest($otherAsset, $otherFilename, $storagePath));
            $this->fail('A thumbnail path that does not belong to the asset named in the route must not be served');
        } catch (NotFoundHttpException) {
            //a path not matching its asset cannot be resolved, which is a not-found response instead of the placeholder
        }

        $this->assertNull($otherAsset->getDao()->getCachedThumbnail($this->thumbnailName, $otherFilename));
        $this->assertNull($otherAsset->getDao()->getCachedThumbnail($this->thumbnailName, basename($storagePath)));
        $this->assertNull($asset->getDao()->getCachedThumbnail($this->thumbnailName, basename($storagePath)));
    }

    /**
     * Whatever is on the storage is still delivered unchanged when its dimensions cannot be
     * determined; it just stays unregistered.
     */
    public function testDeliveringAThumbnailWithUnreadableDimensionsStillStreamsTheFile(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();

        $contents = 'not-an-image-' . str_repeat('x', 1024);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('readStream')->willReturn($stream);
        $storage->method('mimeType')->willReturn('image/jpeg');
        $storage->method('fileSize')->willReturn(strlen($contents));

        $response = $this->withThumbnailStorage(
            $storage,
            fn () => Asset\Service::getStreamedResponseForThumbnail(
                $this->buildThumbnailConfig($asset, $filename),
                $storagePath,
            ),
        );
        $this->assertInstanceOf(StreamedResponse::class, $response);

        ob_start();
        $response->sendContent();
        $delivered = ob_get_clean();

        $this->assertSame($contents, $delivered);
        $this->assertNull($asset->getDao()->getCachedThumbnail($this->thumbnailName, $filename));
    }

    /**
     * Registering the thumbnail is best effort: a failing status cache lookup must not keep a thumbnail
     * that can be read from the storage from being delivered.
     */
    public function testDeliveringAThumbnailAlreadyOnStorageDoesNotDependOnTheStatusCacheLookup(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();
        $contents = Storage::get('thumbnail')->read($storagePath);

        // the lookup has to ask the database, so forget what the runtime cache holds
        $runtimeCache = new ReflectionProperty(Asset\Dao::class, 'thumbnailStatusCache');
        $runtimeCache->setValue(null, []);

        $db = Db::get();
        $db->executeStatement('RENAME TABLE assets_image_thumbnail_cache TO assets_image_thumbnail_cache_unavailable');

        try {
            $response = (new PublicServicesController())->thumbnailAction($this->buildThumbnailRequest($asset, $filename, $storagePath));

            ob_start();
            $response->sendContent();
            $delivered = ob_get_clean();
        } finally {
            $db->executeStatement('RENAME TABLE assets_image_thumbnail_cache_unavailable TO assets_image_thumbnail_cache');
            $runtimeCache->setValue(null, []);
        }

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame($contents, $delivered);
        $this->assertNull($asset->getDao()->getCachedThumbnail($this->thumbnailName, $filename));
    }

    /**
     * generates the thumbnail of the test asset and removes its status cache row again, which
     * leaves what is on the storage of an installation that never registered its thumbnails
     *
     * @return array{string, string} filename and storage path of the thumbnail
     */
    public function testCachedThumbnailIsOnlyStreamedViaItsCanonicalPath(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();
        $config = $this->buildThumbnailConfig($asset, $filename);
        $prefix = (string) Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail'];
        $encode = static fn (string $path): string => implode('/', array_map('rawurlencode', explode('/', $path)));

        $canonical = Asset\Service::getStreamedResponseForThumbnail($config, $prefix . $encode($storagePath));
        $this->assertInstanceOf(StreamedResponse::class, $canonical);

        $dir = dirname($storagePath);
        $variants = [
            'backslash separators' => str_replace('/', '\\', $storagePath),
            'empty segment' => str_replace($dir, str_replace('/', '//', $dir), $storagePath),
        ];
        foreach ($variants as $name => $variant) {
            $this->assertNotSame($storagePath, $variant, $name);
            $response = Asset\Service::getStreamedResponseForThumbnail($config, $prefix . $encode($variant));
            $this->assertNull($response, $name . ' must be rejected');
        }
    }

    public function testCachedThumbnailIsNotStreamedViaEncodedSeparatorSpelling(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();
        $config = $this->buildThumbnailConfig($asset, $filename);
        $prefix = (string) Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail'];
        $encode = static fn (string $path): string => implode('/', array_map('rawurlencode', explode('/', $path)));

        $canonicalUri = $prefix . $encode($storagePath);
        $this->assertInstanceOf(
            StreamedResponse::class,
            Asset\Service::getStreamedResponseForThumbnail($config, $canonicalUri)
        );

        // the last separator written as %2F decodes to the canonical path, but is not the spelling Pimcore emits
        $pos = (int) strrpos($canonicalUri, '/');
        $variant = substr($canonicalUri, 0, $pos) . '%2F' . substr($canonicalUri, $pos + 1);
        $this->assertNotSame($canonicalUri, $variant);
        $this->assertNull(Asset\Service::getStreamedResponseForThumbnail($config, $variant));
    }

    public function testCachedThumbnailIsNotStreamedViaAnotherEncodingOfThePath(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();
        $config = $this->buildThumbnailConfig($asset, $filename);
        $prefix = (string) Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail'];
        $encode = static fn (string $path): string => implode('/', array_map('rawurlencode', explode('/', $path)));

        $canonicalUri = $prefix . $encode($storagePath);
        $this->assertInstanceOf(
            StreamedResponse::class,
            Asset\Service::getStreamedResponseForThumbnail($config, $canonicalUri)
        );

        // each variant decodes to the canonical storage path, but is not the spelling Pimcore emits
        $variants = [
            'encoded hyphen' => str_replace('-thumb__', '%2Dthumb__', $canonicalUri),
            'encoded letter' => str_replace('image-thumb__', '%69mage-thumb__', $canonicalUri),
            'encoded digit of the asset id folder' => (string) preg_replace(
                '#(^|/)' . $asset->getId() . '/#',
                '${1}%3' . substr((string) $asset->getId(), 0, 1) . substr((string) $asset->getId(), 1) . '/',
                $canonicalUri,
                1
            ),
        ];
        foreach ($variants as $name => $variant) {
            $this->assertNotSame($canonicalUri, $variant, $name);
            $this->assertNull(Asset\Service::getStreamedResponseForThumbnail($config, $variant), $name . ' must not be served');
        }
    }

    public function testCanonicalCacheBusterUriStillDeliversTheThumbnail(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();
        $uri = '/cache-buster-' . $asset->getVersionCount() . '/' . ltrim($storagePath, '/');

        $config = $this->buildCacheBusterConfig($asset, $filename, $uri);
        $response = Asset\Service::getStreamedResponseForThumbnail($config, $uri);

        $this->assertInstanceOf(StreamedResponse::class, $response);
    }

    public function testNonCanonicalCacheBusterUrisAreNotServed(): void
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        [$filename, $storagePath] = $this->generateThumbnailWithoutStatusCacheRow();
        $canonical = ltrim($storagePath, '/');
        $dir = dirname($canonical);
        $buster = 'cache-buster-' . $asset->getVersionCount();

        $variants = [
            'backslash separators' => '/' . $buster . '/' . str_replace('/', '\\', $canonical),
            'empty segment' => '/' . $buster . '/' . str_replace($dir, str_replace('/', '//', $dir), $canonical),
            'other folder' => '/' . $buster . '/other-folder/' . $asset->getId() . '/' . basename($dir) . '/' . $filename,
            'double slash after the cache buster' => '/' . $buster . '//' . $canonical,
            'doubled cache buster' => '/' . $buster . '/' . $buster . '/' . $canonical,
            'missing asset id folder' => '/' . $buster . '/' . preg_replace('#(^|/)' . $asset->getId() . '/#', '$1', $canonical, 1),
        ];
        foreach ($variants as $name => $uri) {
            $config = $this->buildCacheBusterConfig($asset, $filename, $uri);
            $response = Asset\Service::getStreamedResponseForThumbnail($config, $uri);
            $this->assertNull($response, $name . ' must not be served');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCacheBusterConfig(Asset $asset, string $filename, string $uri): array
    {
        $config = $this->buildThumbnailConfig($asset, $filename);
        // what the thumbnail route captures as prefix: everything in front of "<type>-thumb__"
        // (the route path is "/{prefix}...", so the captured prefix has no leading slash)
        $config['prefix'] = substr($uri, 1, (int) strpos($uri, 'image-thumb__') - 1);

        return $config;
    }

    private function generateThumbnailWithoutStatusCacheRow(): array
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        $thumbnail = $asset->getThumbnail($this->thumbnailName);
        $asset->clearThumbnails(true);

        $thumbnail->getPath(['deferredAllowed' => false]);
        $storagePath = $thumbnail->getPathReference(true)['storagePath'];
        $filename = $thumbnail->getFilename();
        $this->assertTrue(Storage::get('thumbnail')->fileExists($storagePath));

        $asset->getDao()->deleteFromThumbnailCache($this->thumbnailName, $filename);
        $this->assertNull($asset->getDao()->getCachedThumbnail($this->thumbnailName, $filename));

        return [$filename, $storagePath];
    }

    private function buildThumbnailRequest(Asset $asset, string $filename, string $storagePath): Request
    {
        $request = Request::create($storagePath);
        $request->attributes->set('assetId', $asset->getId());
        $request->attributes->set('thumbnailName', $this->thumbnailName);
        $request->attributes->set('filename', $filename);
        $request->attributes->set('type', 'image');
        $request->attributes->set('prefix', '');

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildThumbnailConfig(Asset $asset, string $filename): array
    {
        return [
            'prefix' => '',
            'type' => 'image',
            'asset_id' => $asset->getId(),
            'thumbnail_name' => $this->thumbnailName,
            'filename' => $filename,
            'file_extension' => strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
        ];
    }

    /**
     * Runs $callback with the thumbnail storage replaced by $storage.
     *
     * Pimcore\Tool\Storage resolves each storage from a tagged service locator, so the whole
     * service is swapped for one backed by a locator that returns $storage for the thumbnail
     * storage and delegates everything else to the original.
     */
    private function withThumbnailStorage(FilesystemOperator $storage, callable $callback): mixed
    {
        $storageService = Pimcore::getContainer()->get(Storage::class);

        // the container refuses to replace an already initialized service, and Storage is
        // initialized long before a test runs, so swap the locator it resolves each storage from
        $property = new ReflectionProperty(Storage::class, 'locator');
        $originalLocator = $property->getValue($storageService);

        $property->setValue($storageService, new class($storage, $originalLocator) implements ContainerInterface {
            public function __construct(
                private FilesystemOperator $thumbnailStorage,
                private ContainerInterface $original,
            ) {
            }

            public function has(string $id): bool
            {
                return $id === 'pimcore.thumbnail.storage' || $this->original->has($id);
            }

            public function get(string $id): mixed
            {
                return $id === 'pimcore.thumbnail.storage'
                    ? $this->thumbnailStorage
                    : $this->original->get($id);
            }
        });

        try {
            return $callback();
        } finally {
            $property->setValue($storageService, $originalLocator);
        }
    }

    public function testThumbnailActionRedirectsToPlaceholderOnGenerationFailure(): void
    {
        // valid JPEG magic bytes so the asset stays an image, but garbage image data
        // so the thumbnail generation fails
        $brokenAsset = TestHelper::createImageAsset('broken', "\xFF\xD8\xFF\xE0" . str_repeat('x', 128));

        $controller = new PublicServicesController();
        $request = new Request(attributes: [
            'assetId' => $brokenAsset->getId(),
            'thumbnailName' => $this->thumbnailName,
            'filename' => 'broken.jpg',
            'type' => 'image',
            'prefix' => '',
        ]);

        $response = $controller->thumbnailAction($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/bundles/pimcorecore/img/filetype-not-supported.svg', $response->getTargetUrl());

        // the public helper for custom asset delivery (see doc/02_Assets/02_Restricting_Public_Asset_Access.md)
        // keeps its nullable contract for a failed generation as well, previously the placeholder
        // path reference ended in a TypeError from writeStream(null) on the thumbnail storage
        $uri = sprintf('/image-thumb__%d__%s/broken.jpg', $brokenAsset->getId(), $this->thumbnailName);
        $this->assertNull(Asset\Service::getStreamedResponseByUri($uri));
    }

    public function testGetStreamedResponseByUriReturnsNullWhenDirectDeliveryReadFails(): void
    {
        $asset = $this->testAsset;

        /** @var Asset\Image $asset */
        $thumbnail = $asset->getThumbnail($this->thumbnailName);

        //generate the thumbnail so the delivery below takes the direct-delivery path
        $thumbnail->getPath(['deferredAllowed' => false]);
        $storagePath = $thumbnail->getPathReference(true)['storagePath'];
        $uri = sprintf('/image-thumb__%d__%s/%s', $asset->getId(), $this->thumbnailName, basename($storagePath));

        //the file is still on the storage but cannot be read, i.e. a storage fault rather than a
        //cache miss, so getStreamedResponseForThumbnail() surfaces the UnableToReadFile
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(true);
        $storage->method('readStream')->willThrowException(UnableToReadFile::fromLocation($storagePath));

        $this->withThumbnailStorage($storage, function () use ($uri) {
            //the public helper for custom asset delivery (see
            //doc/02_Assets/02_Restricting_Public_Asset_Access.md) must keep its ?StreamedResponse
            //contract and swallow the storage error rather than let it escape to project code
            $this->assertNull(Asset\Service::getStreamedResponseByUri($uri));
        });
    }

    public function testThumbnailActionReturnsNotFoundForNonExistingAsset(): void
    {
        $nonExistingAssetId = 999999999;
        $this->assertNull(Asset::getById($nonExistingAssetId));

        $controller = new PublicServicesController();
        $request = new Request(attributes: [
            'assetId' => $nonExistingAssetId,
            'thumbnailName' => $this->thumbnailName,
            'filename' => 'image1.jpg',
            'type' => 'image',
            'prefix' => '',
        ]);

        //previously redirected to the placeholder image, masking the missing asset as a 200/302
        $this->expectException(NotFoundHttpException::class);
        $controller->thumbnailAction($request);
    }

    public function testThumbnailActionRedirectsToPlaceholderOnFailedVideoConversion(): void
    {
        $thumbnailName = 'assettest_video_failed';
        $cacheKey = 'videothumb_' . crc32($thumbnailName);

        $thumbnailConfig = new Asset\Video\Thumbnail\Config();
        $thumbnailConfig->setName($thumbnailName);
        RuntimeCache::set($cacheKey, $thumbnailConfig);

        try {
            $videoAsset = TestHelper::createVideoAsset();
            $videoAsset->setCustomSetting('thumbnails', [
                $thumbnailName => ['status' => 'error', 'formats' => []],
            ]);
            $videoAsset->save();

            $controller = new PublicServicesController();
            $request = new Request(attributes: [
                'assetId' => $videoAsset->getId(),
                'thumbnailName' => $thumbnailName,
                'filename' => 'example.mp4',
                'type' => 'video',
                'prefix' => '',
            ]);

            //Video::getThumbnail() reports the failed conversion as null, which must not be
            //mistaken for a thumbnail that cannot be resolved (404)
            $response = $controller->thumbnailAction($request);

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertSame('/bundles/pimcorecore/img/filetype-not-supported.svg', $response->getTargetUrl());

            //the public video API keeps its nullable contract
            $this->assertNull($videoAsset->getThumbnail($thumbnailName, ['mp4']));
        } finally {
            RuntimeCache::set($cacheKey, null);
        }
    }

    public function testThumbnailActionRedirectsToPlaceholderWhenVideoProcessingFailsWithoutPersistedError(): void
    {
        $thumbnailName = 'assettest_video_unprocessable';
        $cacheKey = 'videothumb_' . crc32($thumbnailName);

        $thumbnailConfig = new Asset\Video\Thumbnail\Config();
        $thumbnailConfig->setName($thumbnailName);
        RuntimeCache::set($cacheKey, $thumbnailConfig);

        $videoAsset = TestHelper::createVideoAsset();

        //a processing failure that is not persisted as an `error` status on the asset (the same
        //way a failed dispatch of the conversion ends): no video adapter is available
        $adapterInstance = new ReflectionProperty(Pimcore\Video::class, 'defaultAdapterInstance');
        $adapterUnavailable = new ReflectionProperty(Pimcore\Video::class, 'defaultAdapterUnavailable');
        $originalInstance = $adapterInstance->getValue();
        $originalUnavailable = $adapterUnavailable->getValue();
        $adapterInstance->setValue(null, null);
        $adapterUnavailable->setValue(null, true);

        try {
            $controller = new PublicServicesController();
            $request = new Request(attributes: [
                'assetId' => $videoAsset->getId(),
                'thumbnailName' => $thumbnailName,
                'filename' => 'example.mp4',
                'type' => 'video',
                'prefix' => '',
            ]);

            $response = $controller->thumbnailAction($request);

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertSame('/bundles/pimcorecore/img/filetype-not-supported.svg', $response->getTargetUrl());
            $this->assertNull($videoAsset->getCustomSetting('thumbnails')[$thumbnailName]['status'] ?? null);
        } finally {
            $adapterInstance->setValue(null, $originalInstance);
            $adapterUnavailable->setValue(null, $originalUnavailable);
            RuntimeCache::set($cacheKey, null);
        }
    }

    public function testThumbnailActionReturnsNotFoundForUnknownVideoThumbnailConfig(): void
    {
        $videoAsset = TestHelper::createVideoAsset();

        $controller = new PublicServicesController();
        $request = new Request(attributes: [
            'assetId' => $videoAsset->getId(),
            'thumbnailName' => 'assettest_video_unknown',
            'filename' => 'example.mp4',
            'type' => 'video',
            'prefix' => '',
        ]);

        $this->expectException(NotFoundHttpException::class);
        $controller->thumbnailAction($request);
    }

    public function testGetStreamInvalidatesStaleStatusCacheWhenFileMissingFromStorage(): void
    {
        $asset = $this->testAsset;
        $thumbnailName = $this->thumbnailName;

        /** @var Asset\Image $asset */
        $thumbConfig = $asset->getThumbnail($thumbnailName);

        //create the thumbnail file and fill the status cache
        $thumbConfig->getPath(['deferredAllowed' => false]);
        $pathReference = $thumbConfig->getPathReference(true);
        $storagePath = $pathReference['storagePath'];
        $filename = $thumbConfig->getFilename();

        $thumbnailStorage = Storage::get('thumbnail');
        $this->assertTrue($thumbnailStorage->fileExists($storagePath));
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $filename));

        //delete just the file on the file system, the status cache entry remains
        $thumbnailStorage->delete($storagePath);

        //the stale status cache entry makes a fresh thumbnail instance report the file as existing
        $thumbnail = $asset->getThumbnail($thumbnailName);
        $this->assertTrue($thumbnail->exists());

        //previously threw an unhandled League\Flysystem\UnableToReadFile
        $this->assertNull($thumbnail->getStream());

        //the stale status cache entry got invalidated ...
        $this->assertNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $filename));

        //... and the memoized path reference discarded, so the very same instance regenerates
        //the thumbnail on the next access instead of pointing at the file that is gone
        $this->assertFalse($thumbnail->exists());

        $stream = $thumbnail->getStream();
        $this->assertIsResource($stream);
        fclose($stream);
        $this->assertTrue($thumbnailStorage->fileExists($storagePath));
        $this->assertNotNull($asset->getDao()->getCachedThumbnailModificationDate($thumbnailName, $filename));
    }

    public function testGetStreamedResponseByUriReturnsNullWhenTheThumbnailCannotBeRead(): void
    {
        [$uri, $storagePath] = $this->generateThumbnailAndBuildDeliveryUri();

        //the storage reports the thumbnail as present and up to date, so both the direct delivery
        //and the thumbnail generation behind it take the "already generated" path - but the read
        //itself fails, e.g. because of a permission or I/O problem, or because the file was removed
        //in between. ImageThumbnailTrait::getStream() deliberately rethrows in that case.
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(true);
        $storage->method('lastModified')->willReturn(time());
        $storage->method('fileSize')->willReturn(12345);
        $storage->method('readStream')->willThrowException(UnableToReadFile::fromLocation($storagePath));

        $this->withThumbnailStorage($storage, function () use ($uri) {
            //the public helper for custom asset delivery (see
            //doc/02_Assets/02_Restricting_Public_Asset_Access.md) is documented as returning
            //?StreamedResponse, so the storage failure must not reach the calling project code
            $this->assertNull(Asset\Service::getStreamedResponseByUri($uri));
        });
    }

    public function testGetStreamedResponseByUriReturnsNullWhenThumbnailMetadataCannotBeRetrieved(): void
    {
        [$uri, $storagePath] = $this->generateThumbnailAndBuildDeliveryUri();

        //the read succeeds but the storage cannot stat the file afterwards, which is what a briefly
        //unavailable remote adapter looks like between two calls - the helper must not leak that either
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(true);
        $storage->method('lastModified')->willReturn(time());
        $storage->method('readStream')->willReturnCallback(static fn () => fopen('php://memory', 'rb'));
        $storage->method('mimeType')->willReturn('image/jpeg');
        $storage->method('fileSize')->willThrowException(UnableToRetrieveMetadata::fileSize($storagePath));

        $this->withThumbnailStorage($storage, function () use ($uri) {
            $this->assertNull(Asset\Service::getStreamedResponseByUri($uri));
        });
    }

    /**
     * generates the thumbnail of the test asset so the delivery under test takes the
     * direct-delivery path, and returns its delivery uri and storage path
     *
     * @return array{string, string}
     */
    private function generateThumbnailAndBuildDeliveryUri(): array
    {
        /** @var Asset\Image $asset */
        $asset = $this->testAsset;
        $thumbnail = $asset->getThumbnail($this->thumbnailName);

        $thumbnail->getPath(['deferredAllowed' => false]);
        $storagePath = $thumbnail->getPathReference(true)['storagePath'];

        //the canonical delivery uri is the thumbnail's real storage path
        $uri = '/' . ltrim($storagePath, '/');

        return [$uri, $storagePath];
    }
}
