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

namespace Pimcore\Tests\Unit\Helper;

use Doctrine\Persistence\ConnectionRegistry;
use LogicException;
use Pimcore;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Tests\Support\Test\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use stdClass;
use Symfony\Component\HttpKernel\KernelInterface;
use WeakReference;

class LongRunningHelperTest extends TestCase
{
    private const KEY_KEEP = 'long_running_helper_test_keep';

    private const KEY_REMOVE = 'long_running_helper_test_remove';

    private LongRunningHelper $helper;

    protected function setUp(): void
    {
        parent::setUp();

        $connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $connectionRegistry->method('getConnections')->willReturn([]);

        $this->helper = new LongRunningHelper($connectionRegistry);
        $this->helper->setLogger(new NullLogger());
    }

    protected function tearDown(): void
    {
        foreach ([self::KEY_KEEP, self::KEY_REMOVE] as $key) {
            if (RuntimeCache::isRegistered($key)) {
                RuntimeCache::getInstance()->offsetUnset($key);
            }
        }

        parent::tearDown();
    }

    public function testRemoveProtectedItemsOnlyRemovesTheGivenItems(): void
    {
        $this->helper->addPimcoreRuntimeCacheProtectedItems([self::KEY_KEEP, self::KEY_REMOVE]);
        $this->helper->removePimcoreRuntimeCacheProtectedItems([self::KEY_REMOVE]);

        RuntimeCache::set(self::KEY_KEEP, 'keep');
        RuntimeCache::set(self::KEY_REMOVE, 'remove');

        $this->helper->cleanUp();

        $this->assertTrue(
            RuntimeCache::isRegistered(self::KEY_KEEP),
            'A protected item that was not removed must survive the clean-up'
        );
        $this->assertSame('keep', RuntimeCache::get(self::KEY_KEEP));
        $this->assertFalse(
            RuntimeCache::isRegistered(self::KEY_REMOVE),
            'An item removed from the protected list must be cleared'
        );
    }

    public function testRemoveProtectedItemsWithEmptyListKeepsAllProtectedItems(): void
    {
        $this->helper->addPimcoreRuntimeCacheProtectedItems([self::KEY_KEEP]);
        $this->helper->removePimcoreRuntimeCacheProtectedItems([]);

        RuntimeCache::set(self::KEY_KEEP, 'keep');

        $this->helper->cleanUp();

        $this->assertTrue(RuntimeCache::isRegistered(self::KEY_KEEP));
    }

    public function testCleanUpWorksWhileTheGlobalKernelIsShutDown(): void
    {
        $this->helper->addPimcoreRuntimeCacheProtectedItems([self::KEY_KEEP]);
        RuntimeCache::set(self::KEY_KEEP, 'before shutdown');
        RuntimeCache::set(self::KEY_REMOVE, 'remove');

        $this->cleanUpWhileTheGlobalKernelIsShutDown();

        $this->assertFalse(RuntimeCache::isRegistered(self::KEY_REMOVE));
        $this->assertSame('before shutdown', RuntimeCache::get(self::KEY_KEEP));

        // once the kernel is back, the next clean-up keeps a value written meanwhile...
        RuntimeCache::set(self::KEY_KEEP, 'after shutdown');
        $this->helper->cleanUp();

        $this->assertSame('after shutdown', RuntimeCache::get(self::KEY_KEEP));

        // ...and does not restore a value removed meanwhile
        $this->cleanUpWhileTheGlobalKernelIsShutDown();
        RuntimeCache::getInstance()->offsetUnset(self::KEY_KEEP);
        $this->helper->cleanUp();

        $this->assertFalse(RuntimeCache::isRegistered(self::KEY_KEEP));
    }

    public function testCleanUpWithoutContainerReleasesTheCacheFilledBeforeTheContainer(): void
    {
        $instance = new ReflectionProperty(RuntimeCache::class, 'instance');
        $tempInstance = new ReflectionProperty(RuntimeCache::class, 'tempInstance');
        // No kernel rather than a throwing one: Xdebug's develop mode keeps the objects held by the frames an exception
        // crossed, which would report a leak here.
        $kernel = new ReflectionProperty(Pimcore::class, 'kernel');
        $previousInstance = $instance->getValue();
        $previousKernel = $kernel->getValue();

        try {
            $kernel->setValue(null, null);
            $instance->setValue(null, null);
            $tempInstance->setValue(null, null);

            $object = new stdClass();
            RuntimeCache::set(self::KEY_REMOVE, $object);
            $reference = WeakReference::create($object);
            unset($object);

            $this->helper->cleanUp();
            gc_collect_cycles();

            $this->assertNull($reference->get());
        } finally {
            $kernel->setValue(null, $previousKernel);
            $instance->setValue(null, $previousInstance);
        }
    }

    private function cleanUpWhileTheGlobalKernelIsShutDown(): void
    {
        $this->withShutDownGlobalKernel(fn () => $this->helper->cleanUp());
    }

    private function withShutDownGlobalKernel(callable $callback): mixed
    {
        $kernel = Pimcore::getKernel();
        $this->assertNotNull($kernel);

        $shutDownKernel = $this->createStub(KernelInterface::class);
        $shutDownKernel->method('getContainer')
            ->willThrowException(new LogicException('Cannot retrieve the container from a non-booted kernel.'));
        Pimcore::setKernel($shutDownKernel);

        try {
            return $callback();
        } finally {
            Pimcore::setKernel($kernel);
        }
    }

    public function testRemoveProtectedItemsIgnoresUnknownItems(): void
    {
        $this->helper->addPimcoreRuntimeCacheProtectedItems([self::KEY_KEEP]);
        $this->helper->removePimcoreRuntimeCacheProtectedItems(['long_running_helper_test_unknown']);

        RuntimeCache::set(self::KEY_KEEP, 'keep');

        $this->helper->cleanUp();

        $this->assertTrue(RuntimeCache::isRegistered(self::KEY_KEEP));
    }
}
