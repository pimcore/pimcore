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

namespace Pimcore\Tests\Unit\Model\Asset;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use Pimcore;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Asset\Image\ThumbnailInterface;
use Pimcore\Model\Asset\Service;
use Pimcore\Model\Asset\Video;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tool\Storage;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @internal
 */
class ServiceTest extends TestCase
{
    public function testGetStreamedResponseForThumbnailRethrowsWhenDirectDeliveryReadFails(): void
    {
        $uri = '/testimage/1/image-thumb__1__unittest/testimage.jpg';

        $storage = $this->createMock(FilesystemOperator::class);
        // the read fails and the file is still there afterwards, i.e. a storage fault rather
        // than a cache miss - regenerating would mask it on every single request
        $storage->method('fileExists')->willReturn(true);
        $storage->method('readStream')->willThrowException(UnableToReadFile::fromLocation($uri));

        $this->expectException(UnableToReadFile::class);
        Service::getStreamedResponseForThumbnail([
            'type' => 'image',
            'asset_id' => 1,
            'thumbnail_name' => 'unittest',
            'filename' => 'testimage.jpg',
            'file_extension' => 'jpg',
            'prefix' => '',
        ], $uri, $storage);
    }

    public function testGetStreamedResponseForThumbnailFallsThroughWhenFileDisappears(): void
    {
        $uri = '/testimage/0/image-thumb__0__unittest/testimage.jpg';

        $storage = $this->createMock(FilesystemOperator::class);
        // the read fails and the re-check finds the file gone (there is no pre-check any more
        // since #19135, so this is the only fileExists() call)
        $storage->method('fileExists')->willReturn(false);
        $storage->method('readStream')->willThrowException(UnableToReadFile::fromLocation($uri));

        // falls through to the regular thumbnail resolution, which cannot resolve the
        // non-existing asset and returns null (-> 404 at the controller). Asset id 0 is
        // rejected by Asset::getById()'s guard before any DAO access, keeping this test
        // runnable on unit environments without database support.
        $response = Service::getStreamedResponseForThumbnail([
            'type' => 'image',
            'asset_id' => 0,
            'thumbnail_name' => 'unittest',
            'filename' => 'testimage.jpg',
            'file_extension' => 'jpg',
            'prefix' => '',
        ], $uri, $storage);

        $this->assertNull($response);
    }
    public function testGetStreamedResponseFromImageThumbnailReturnsNullOnGenerationError(): void
    {
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn([
            'type' => 'error',
            'src' => '/bundles/pimcorecore/img/filetype-not-supported.svg',
        ]);

        // the nullable contract of this public helper also applies to failed generations;
        // none of the stream/metadata operations may run for the placeholder path reference
        $thumbnail->expects($this->never())->method('getStream');
        $thumbnail->expects($this->never())->method('getMimeType');
        $thumbnail->expects($this->never())->method('getFileSize');

        $response = Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            'filename' => 'testimage.jpg',
        ]);

        $this->assertNull($response);
    }

    public function testGetStreamedResponseFromImageThumbnailReturnsNullForMissingStream(): void
    {
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn([
            'type' => 'thumbnail',
            'src' => '/testimage/1/image-thumb__1__unittest/testimage.jpg',
            'storagePath' => '/testimage/1/image-thumb__1__unittest/testimage.jpg',
        ]);
        $thumbnail->method('getStream')->willReturn(null);

        // none of the metadata/copy operations may run on a missing stream, they
        // would fail on the storage or with a TypeError (writeStream(null))
        $thumbnail->expects($this->never())->method('getMimeType');
        $thumbnail->expects($this->never())->method('getFileSize');

        $response = Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            'filename' => 'testimage.jpg',
        ]);

        $this->assertNull($response);
    }

    public function testGetStreamedResponseFromImageThumbnailDoesNotMirrorAssetPassthroughUnderRequestedExtension(): void
    {
        // a pass-through path reference points at the original asset's own bytes, so it must
        // never be copied into thumbnail storage under a caller-chosen extension
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn([
            'type' => 'asset',
            'src' => '/original-asset.svg',
        ]);
        $thumbnail->method('getStream')->willReturn(fopen('php://memory', 'r+'));
        $thumbnail->method('getMimeType')->willReturn('image/svg+xml');
        $thumbnail->method('getFileSize')->willReturn(0);

        $storageMock = $this->createMock(FilesystemOperator::class);
        $storageMock->expects($this->never())->method('fileExists');
        $storageMock->expects($this->never())->method('writeStream');
        $storageMock->expects($this->never())->method('readStream');

        $response = $this->withThumbnailStorage($storageMock, fn () => Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            // the requested extension differs from the asset's own and is deliberately an allowed
            // format, so only the pass-through guard (not the allowlist) can prevent the copy
            'filename' => 'zzz-totally-unrelated.png',
        ]));

        $this->assertInstanceOf(StreamedResponse::class, $response);
    }

    public function testGetStreamedResponseFromImageThumbnailDoesNotMirrorUnknownPathReferenceType(): void
    {
        // the guard is fail-closed: only a generated thumbnail (type === 'thumbnail') may be
        // mirrored, so a custom or future path reference type must not reach the storage write
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn([
            'type' => 'custom-type',
            'src' => '/testimage/1/image-thumb__1__unittest/testimage.jpeg',
        ]);
        $thumbnail->method('getStream')->willReturn(fopen('php://memory', 'r+'));
        $thumbnail->method('getMimeType')->willReturn('image/jpeg');
        $thumbnail->method('getFileSize')->willReturn(0);

        $storageMock = $this->createMock(FilesystemOperator::class);
        $storageMock->expects($this->never())->method('fileExists');
        $storageMock->expects($this->never())->method('writeStream');
        $storageMock->expects($this->never())->method('readStream');

        $response = $this->withThumbnailStorage($storageMock, fn () => Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            // an allowed format, so only the positive type check can prevent the copy
            'filename' => 'testimage.png',
        ]));

        $this->assertInstanceOf(StreamedResponse::class, $response);
    }

    public function testGetStreamedResponseFromImageThumbnailDoesNotWriteDisallowedRequestedFormat(): void
    {
        // even for a real generated thumbnail (not a pass-through), the requested extension
        // must be a configured allowed format before it is mirrored into thumbnail storage
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn([
            'type' => 'thumbnail',
            'src' => '/testimage/1/image-thumb__1__unittest/testimage.jpeg',
        ]);
        $thumbnail->method('getStream')->willReturn(fopen('php://memory', 'r+'));
        $thumbnail->method('getMimeType')->willReturn('image/jpeg');
        $thumbnail->method('getFileSize')->willReturn(0);

        $storageMock = $this->createMock(FilesystemOperator::class);
        $storageMock->expects($this->never())->method('fileExists');
        $storageMock->expects($this->never())->method('writeStream');
        $storageMock->expects($this->never())->method('readStream');

        $response = $this->withThumbnailStorage($storageMock, fn () => Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            'filename' => 'testimage.php',
        ]));

        $this->assertInstanceOf(StreamedResponse::class, $response);
    }

    public function testGetStreamedResponseFromImageThumbnailStillMirrorsAllowedAutoFormatMismatch(): void
    {
        // legitimate case the copy exists for: an auto-optimized thumbnail generated as jpeg but
        // requested as png must still be mirrored under the requested (allowed) extension
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn([
            'type' => 'thumbnail',
            'src' => '/testimage/1/image-thumb__1__unittest/testimage.jpeg',
        ]);
        $stream = fopen('php://memory', 'r+');
        $thumbnail->method('getStream')->willReturn($stream);
        $thumbnail->method('getMimeType')->willReturn('image/jpeg');
        $thumbnail->method('getFileSize')->willReturn(0);

        $requestedPath = '/testimage/1/image-thumb__1__unittest/testimage.png';

        $storageMock = $this->createMock(FilesystemOperator::class);
        $storageMock->expects($this->once())
            ->method('fileExists')
            ->with($requestedPath)
            ->willReturn(false);
        $storageMock->expects($this->once())
            ->method('writeStream')
            ->with($requestedPath, $stream);
        $storageMock->expects($this->once())
            ->method('readStream')
            ->with($requestedPath)
            ->willReturn(fopen('php://memory', 'r+'));

        $response = $this->withThumbnailStorage($storageMock, fn () => Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            'filename' => 'testimage.png',
        ]));

        $this->assertInstanceOf(StreamedResponse::class, $response);
    }

    /**
     * @dataProvider traversalUriProvider
     */
    public function testGetStreamedResponseForThumbnailRejectsTraversalPaths(string $uri): void
    {
        $storageMock = $this->createMock(FilesystemOperator::class);
        $storageMock->expects($this->never())->method('readStream');
        $storageMock->expects($this->never())->method('fileSize');
        $storageMock->expects($this->never())->method('mimeType');

        $response = $this->withThumbnailStorage($storageMock, fn () => Service::getStreamedResponseForThumbnail([
            'type' => 'video',
            'asset' => null,
        ], $uri));

        $this->assertNull($response);
    }

    public static function traversalUriProvider(): array
    {
        return [
            'encoded slashes' => ['/image-thumb__1__thumb/base..%2F..%2F..%2F..%2Fconfig%2Fsystem.yml'],
            'encoded dot segments' => ['/image-thumb__1__thumb/%2e%2e/%2e%2e/config/system.yml'],
            'literal dot segments' => ['/image-thumb__1__thumb/../../../config/system.yml'],
            'backslash segments' => ['/image-thumb__1__thumb/..%5C..%5Cconfig%5Csystem.yml'],
            'encoded backslash after folder' => ['/protected%5Cfolder/1/image-thumb__1__thumb/a.jpg'],
            'literal backslash after folder' => ['/protected\folder/1/image-thumb__1__thumb/a.jpg'],
            'empty interior segment' => ['/protected//folder/1/image-thumb__1__thumb/a.jpg'],
            'nul byte' => ['/image-thumb__1__thumb/foo.jpg%00.png'],
        ];
    }

    public function testGetStreamedResponseForThumbnailStillStreamsEncodedFilename(): void
    {
        $prefix = (string) Pimcore\Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail'];
        $this->registerRootVideoAsset(987001);
        $path = '/987001/video-thumb__987001__thumb/my file ä.jpg';
        $uri = $prefix . implode('/', array_map('rawurlencode', explode('/', $path)));

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'content');
        rewind($stream);

        $storageMock = $this->createMock(FilesystemOperator::class);
        $storageMock->expects($this->once())->method('readStream')
            ->with($path)->willReturn($stream);
        $storageMock->method('fileSize')->willReturn(7);
        $storageMock->method('mimeType')->willReturn('image/jpeg');

        $response = $this->withThumbnailStorage($storageMock, fn () => Service::getStreamedResponseForThumbnail([
            'type' => 'video',
            'asset' => null,
            'asset_id' => 987001,
            'thumbnail_name' => 'thumb',
        ], $uri));

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSvgPassthroughResponseCarriesRestrictiveHeaders(): void
    {
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn(['type' => 'asset', 'src' => '/foo/bar.svg']);
        $thumbnail->method('getStream')->willReturn(fopen('php://memory', 'r+'));
        $thumbnail->method('getMimeType')->willReturn('image/svg+xml');
        $thumbnail->method('getFileSize')->willReturn(0);

        $response = Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            'filename' => 'bar.svg',
        ]);

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('sandbox', $csp);
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('image/svg+xml', $response->headers->get('Content-Type'));
    }

    public function testRasterThumbnailResponseGetsNosniffOnly(): void
    {
        $thumbnail = $this->createMock(ThumbnailInterface::class);
        $thumbnail->method('getPathReference')->willReturn(['type' => 'asset', 'src' => '/foo/bar.jpg']);
        $thumbnail->method('getStream')->willReturn(fopen('php://memory', 'r+'));
        $thumbnail->method('getMimeType')->willReturn('image/jpeg');
        $thumbnail->method('getFileSize')->willReturn(0);

        $response = Service::getStreamedResponseFromImageThumbnail($thumbnail, [
            'type' => 'image',
            'filename' => 'bar.jpg',
        ]);

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertFalse($response->headers->has('Content-Disposition'));
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function testCachedSvgThumbnailFastPathCarriesRestrictiveHeaders(): void
    {
        foreach (['image/svg+xml', 'text/xml', 'text/plain'] as $mime) {
            $prefix = (string) Pimcore\Config::getSystemConfiguration('assets')['frontend_prefixes']['thumbnail'];
            $this->registerRootVideoAsset(987002);
            $path = '/987002/video-thumb__987002__thumb/vector.svg';
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, '<svg/>');
            rewind($stream);

            $storageMock = $this->createMock(FilesystemOperator::class);
            $storageMock->method('readStream')->willReturn($stream);
            $storageMock->method('fileSize')->willReturn(6);
            $storageMock->method('mimeType')->willReturn($mime);

            $response = $this->withThumbnailStorage($storageMock, fn () => Service::getStreamedResponseForThumbnail([
                'type' => 'video',
                'asset' => null,
                'asset_id' => 987002,
                'thumbnail_name' => 'thumb',
            ], $prefix . $path));

            $this->assertInstanceOf(StreamedResponse::class, $response);
            $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        }
    }

    private function registerRootVideoAsset(int $id): void
    {
        $asset = new Video();
        $asset->setId($id);
        $asset->setPath('/');
        RuntimeCache::set('asset_' . $id, $asset);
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
}
