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

namespace Pimcore\Tests\Unit\HttpKernel;

use PHPUnit\Framework\TestCase;
use Pimcore\Kernel;
use ReflectionMethod;

class KernelTest extends TestCase
{
    /**
     * Symfony's MicroKernelTrait declares these methods as private, which makes them no part of
     * its public API (their signature changed between minor versions). The kernel must not widen
     * their visibility, otherwise they become an extension point of Pimcore\Kernel by accident.
     */
    public function testMicroKernelTraitHooksAreNotExposed(): void
    {
        foreach (['configureContainer', 'configureRoutes'] as $method) {
            $reflection = new ReflectionMethod(Kernel::class, $method);

            $this->assertTrue($reflection->isPrivate(), sprintf('%s::%s() must stay private', Kernel::class, $method));
            $this->assertFalse($reflection->isProtected(), sprintf('%s::%s() must not be protected', Kernel::class, $method));
            $this->assertFalse($reflection->isPublic(), sprintf('%s::%s() must not be public', Kernel::class, $method));
        }
    }
}
