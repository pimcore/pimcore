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

namespace Pimcore\Tests\Unit\Tool;

use PHPUnit\Framework\TestCase;
use Pimcore\Tool\MaintenanceModeHelper;
use ReflectionClass;
use Symfony\Component\HttpFoundation\RequestStack;

class MaintenanceModeHelperTest extends TestCase
{
    public function testCanBeCreatedWithoutDatabaseConnection(): void
    {
        $helper = new MaintenanceModeHelper(new RequestStack());

        $this->assertInstanceOf(MaintenanceModeHelper::class, $helper);
    }

    public function testConstructorOnlyDependsOnRequestStack(): void
    {
        $constructor = (new ReflectionClass(MaintenanceModeHelper::class))->getConstructor();

        $this->assertNotNull($constructor);
        $this->assertSame(
            ['requestStack'],
            array_map(static fn ($parameter) => $parameter->getName(), $constructor->getParameters())
        );
    }
}
