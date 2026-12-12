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

namespace Pimcore\Tests\Unit\CoreBundle\DependencyInjection;

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use League\FlysystemBundle\FlysystemBundle;
use Pimcore\Asset\StorageQueue\QueueAwareStorageAdapter;
use Pimcore\Asset\StorageQueue\StorageOperationQueueProcessor;
use Pimcore\Bundle\CoreBundle\DependencyInjection\Compiler\StorageQueueStoragePass;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The queue-aware adapters decorate the Flysystem adapter services of the asset, thumbnail and
 * asset_cache storages. league/flysystem-bundle registers no `flysystem.adapter.<storage>` service
 * for a storage that uses its `lazy` adapter (it only forwards to another storage chosen at
 * runtime), so there is nothing to decorate: the container must still compile while the queue is
 * off, and refuse a lazy storage - instead of silently skipping it - while the queue is on.
 *
 * Compiles a real container: the real queue service definitions of the CoreBundle and the real
 * FlysystemExtension.
 */
class StorageQueueStorageWiringTest extends Unit
{
    private const STORAGES = ['asset', 'thumbnail', 'asset_cache'];

    private string $directory;

    protected function _before(): void
    {
        $this->directory = sys_get_temp_dir() . '/pimcore-storage-queue-wiring-' . bin2hex(random_bytes(4));
    }

    protected function _after(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testLazyStoragesCompileWhileTheQueueIsDisabled(): void
    {
        $container = $this->buildContainer(false, self::STORAGES);
        $container->compile();

        foreach (self::STORAGES as $storage) {
            $this->assertFalse(
                $container->has('flysystem.adapter.pimcore.' . $storage . '.storage'),
                'a lazy storage has no adapter service, so nothing is decorated for it'
            );
        }
        $this->assertInstanceOf(
            StorageOperationQueueProcessor::class,
            $container->get('pimcore.asset.storage_queue.processor')
        );
    }

    public function testLazyStoragesPickingTheirSourceFromAnEnvironmentVariableWorkWhileTheQueueIsDisabled(): void
    {
        // a project that switches the backend per environment:
        //     source: 'pimcore.asset.storage.%env(STORAGE_SYSTEM)%'
        putenv('STORAGE_SYSTEM=local');

        try {
            $container = $this->buildContainer(false, self::STORAGES, true);
            // resolves the environment variable like the container of a running application does
            $container->compile(true);

            foreach (self::STORAGES as $storage) {
                $container->get('pimcore.' . $storage . '.storage')->write('file.txt', $storage);

                $this->assertSame(
                    $storage,
                    file_get_contents($this->directory . '/' . $storage . '/file.txt'),
                    'the lazy storage forwards to the backend chosen by the environment variable'
                );
            }
        } finally {
            putenv('STORAGE_SYSTEM');
        }
    }

    public function testRegularStoragesAreStillDecoratedWhileTheQueueIsDisabled(): void
    {
        $container = $this->buildContainer(false, []);
        $container->compile();

        foreach (self::STORAGES as $storage) {
            $this->assertInstanceOf(
                QueueAwareStorageAdapter::class,
                $container->get('flysystem.adapter.pimcore.' . $storage . '.storage')
            );
        }
    }

    public function testRegularStoragesAreDecoratedWhileTheQueueIsEnabled(): void
    {
        $container = $this->buildContainer(true, []);
        $container->compile();

        foreach (self::STORAGES as $storage) {
            $this->assertInstanceOf(
                QueueAwareStorageAdapter::class,
                $container->get('flysystem.adapter.pimcore.' . $storage . '.storage')
            );
        }
        $this->assertInstanceOf(
            StorageOperationQueueProcessor::class,
            $container->get('pimcore.asset.storage_queue.processor')
        );
    }

    public function testOnlyTheRegularStoragesAreDecoratedWhenSomeStoragesAreLazy(): void
    {
        $container = $this->buildContainer(false, ['thumbnail']);
        $container->compile();

        $this->assertInstanceOf(
            QueueAwareStorageAdapter::class,
            $container->get('flysystem.adapter.pimcore.asset.storage')
        );
        $this->assertInstanceOf(
            QueueAwareStorageAdapter::class,
            $container->get('flysystem.adapter.pimcore.asset_cache.storage')
        );
        $this->assertFalse($container->has('flysystem.adapter.pimcore.thumbnail.storage'));
    }

    public function testLazyStorageIsRefusedWhileTheQueueIsEnabled(): void
    {
        $container = $this->buildContainer(true, ['thumbnail']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('pimcore.thumbnail.storage');

        $container->compile();
    }

    public function testLazyStorageIsRefusedWhenTheQueueFlagIsAnEnvironmentPlaceholder(): void
    {
        // the value of the variable is not known while the container is compiled: it must not
        // silently end up with an undecorated storage when it turns out to be true at runtime
        $container = $this->buildContainer('%env(bool:STORAGE_QUEUE_ENABLED)%', ['asset']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('pimcore.asset.storage');

        $container->compile();
    }

    public function testRegularStoragesAreDecoratedWhenTheQueueFlagIsAnEnvironmentPlaceholder(): void
    {
        putenv('STORAGE_QUEUE_ENABLED=0');

        try {
            $container = $this->buildContainer('%env(bool:STORAGE_QUEUE_ENABLED)%', []);
            $container->compile();

            foreach (self::STORAGES as $storage) {
                $this->assertInstanceOf(
                    QueueAwareStorageAdapter::class,
                    $container->get('flysystem.adapter.pimcore.' . $storage . '.storage')
                );
            }
        } finally {
            putenv('STORAGE_QUEUE_ENABLED');
        }
    }

    /**
     * @param bool|string $queueEnabled the value of the flag, a string for an environment placeholder
     * @param list<string> $lazyStorages the storages (asset, thumbnail, asset_cache) that use the lazy adapter
     * @param bool $sourceFromEnvironment whether the lazy storages pick their source with the STORAGE_SYSTEM environment variable
     */
    private function buildContainer(bool|string $queueEnabled, array $lazyStorages, bool $sourceFromEnvironment = false): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('pimcore.assets.storage_operation_queue.enabled', $queueEnabled);
        $container->setParameter('pimcore.assets.storage_operation_queue.resolve_frontend_paths', true);

        $this->loadQueueServices($container);

        // FlysystemExtension calls the tagged_locator() helper, which is defined in the file of this
        // class and which an application kernel has loaded by the time its extensions run
        class_exists(ContainerConfigurator::class);

        // registered the way a kernel does it: the bundle adds the adapter builders (local, lazy, ...)
        $flysystem = new FlysystemBundle();
        $container->registerExtension($flysystem->getContainerExtension());
        $flysystem->build($container);
        $container->loadFromExtension('flysystem', ['storages' => $this->storages($lazyStorages, $sourceFromEnvironment)]);

        $container->addCompilerPass(new StorageQueueStoragePass());
        $container->addCompilerPass($this->exposeServicesForAssertions());

        return $container;
    }

    /**
     * Loads the real services.yaml of the CoreBundle, then keeps only the storage queue services -
     * the rest of the core needs a booted application and is not what is under test.
     */
    private function loadQueueServices(ContainerBuilder $container): void
    {
        (new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../../../bundles/CoreBundle/config')))
            ->load('services.yaml');

        $isQueueService = static fn (string $id): bool => str_starts_with($id, 'pimcore.asset.storage_queue.')
            || str_starts_with($id, 'Pimcore\\Asset\\StorageQueue\\');

        foreach (array_keys($container->getDefinitions()) as $id) {
            if (!$isQueueService($id)) {
                $container->removeDefinition($id);
            }
        }
        foreach (array_keys($container->getAliases()) as $id) {
            if (!$isQueueService($id)) {
                $container->removeAlias($id);
            }
        }

        // what the queue services depend on
        $container->setDefinition('doctrine.dbal.default_connection', (new Definition(Connection::class))->setSynthetic(true));
        $container->set('doctrine.dbal.default_connection', $this->createStub(Connection::class));
        $container->setDefinition('logger', new Definition(NullLogger::class));
    }

    /**
     * @param list<string> $lazyStorages
     *
     * @return array<string, array<string, mixed>>
     */
    private function storages(array $lazyStorages, bool $sourceFromEnvironment): array
    {
        $storages = [];
        foreach (self::STORAGES as $storage) {
            $name = 'pimcore.' . $storage . '.storage';
            $storages[$name] = [
                'adapter' => 'local',
                'options' => ['directory' => $this->directory . '/' . $storage],
            ];

            if (in_array($storage, $lazyStorages, true)) {
                // as in a project that switches the backend per environment
                $storages[$name . '.local'] = $storages[$name];
                $storages[$name] = ['adapter' => 'lazy', 'options' => [
                    'source' => $name . ($sourceFromEnvironment ? '.%env(STORAGE_SYSTEM)%' : '.local'),
                ]];
            }
        }

        return $storages;
    }

    /**
     * Services are private and removed once compiled when nobody uses them.
     */
    private function exposeServicesForAssertions(): CompilerPassInterface
    {
        return new class() implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach (['asset', 'thumbnail', 'asset_cache'] as $storage) {
                    foreach (['flysystem.adapter.pimcore.' . $storage . '.storage', 'pimcore.' . $storage . '.storage'] as $id) {
                        if ($container->hasDefinition($id)) {
                            $container->getDefinition($id)->setPublic(true);
                        }
                    }
                }

                $container->getDefinition('pimcore.asset.storage_queue.processor')->setPublic(true);
            }
        };
    }
}
