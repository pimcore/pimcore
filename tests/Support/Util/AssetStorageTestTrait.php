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

namespace Pimcore\Tests\Support\Util;

use Closure;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToMoveFile;
use Pimcore;
use Pimcore\Tool\Storage;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;

/**
 * Replaces the asset storage by a local one in a temporary directory, whose moves can be observed and made to fail.
 * Call restoreAssetStorage() in tearDown().
 *
 * @internal
 */
trait AssetStorageTestTrait
{
    private ?ContainerInterface $originalStorageLocator = null;

    private ?string $assetStorageRoot = null;

    /**
     * @param Closure(string, string): void $beforeMove see createAssetStorageAdapter()
     */
    private function replaceAssetStorage(Closure $beforeMove, bool $renamesDirectories = true): Filesystem
    {
        return $this->useAssetStorageAdapter($this->createAssetStorageAdapter($beforeMove, $renamesDirectories));
    }

    /**
     * @param Closure(string, string): void $beforeMove gets the source and the destination without leading slashes, an
     *      exception thrown by it lets the move fail
     * @param bool $renamesDirectories false: directories cannot be moved in one step, like on an object storage
     */
    private function createAssetStorageAdapter(Closure $beforeMove, bool $renamesDirectories = true): FilesystemAdapter
    {
        return new class($this->createAssetStorageRoot(), $beforeMove, $renamesDirectories) extends LocalFilesystemAdapter {
            public function __construct(
                private readonly string $root,
                private readonly Closure $beforeMove,
                private readonly bool $renamesDirectories,
            ) {
                parent::__construct($root);
            }

            public function move(string $source, string $destination, Config $config): void
            {
                ($this->beforeMove)($source, $destination);

                if (!$this->renamesDirectories && is_dir($this->root . '/' . $source)) {
                    throw UnableToMoveFile::fromLocationTo($source, $destination);
                }

                parent::move($source, $destination, $config);
            }
        };
    }

    private function createAssetStorageRoot(): string
    {
        return $this->assetStorageRoot = sys_get_temp_dir() . '/' . uniqid('asset-storage-', true);
    }

    private function useAssetStorageAdapter(FilesystemAdapter $adapter): Filesystem
    {
        $storage = new Filesystem($adapter);

        // the container refuses to replace an already initialized service, so the locator of the service is swapped
        $storageService = Pimcore::getContainer()->get(Storage::class);
        $property = new ReflectionProperty(Storage::class, 'locator');
        $this->originalStorageLocator ??= $property->getValue($storageService);

        $property->setValue($storageService, new class($storage, $this->originalStorageLocator) implements ContainerInterface {
            public function __construct(
                private readonly Filesystem $assetStorage,
                private readonly ContainerInterface $original,
            ) {
            }

            public function has(string $id): bool
            {
                return $id === 'pimcore.asset.storage' || $this->original->has($id);
            }

            public function get(string $id): mixed
            {
                return $id === 'pimcore.asset.storage' ? $this->assetStorage : $this->original->get($id);
            }
        });

        return $storage;
    }

    private function restoreAssetStorage(): void
    {
        if ($this->originalStorageLocator !== null) {
            $property = new ReflectionProperty(Storage::class, 'locator');
            $property->setValue(Pimcore::getContainer()->get(Storage::class), $this->originalStorageLocator);
            $this->originalStorageLocator = null;
        }

        if ($this->assetStorageRoot !== null) {
            (new SymfonyFilesystem())->remove($this->assetStorageRoot);
            $this->assetStorageRoot = null;
        }
    }
}
