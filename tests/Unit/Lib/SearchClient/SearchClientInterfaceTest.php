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

namespace Pimcore\Tests\Unit\Lib\SearchClient;

use Codeception\Test\Unit;
use Pimcore\SearchClient\SearchClientInterface;
use ReflectionMethod;
use ReflectionNamedType;
use stdClass;

class SearchClientInterfaceTest extends Unit
{
    public function testInterfaceDeclaresGetOriginalClient(): void
    {
        self::assertTrue(
            method_exists(SearchClientInterface::class, 'getOriginalClient'),
            'SearchClientInterface must expose the wrapped library client.'
        );

        $method = new ReflectionMethod(SearchClientInterface::class, 'getOriginalClient');

        self::assertTrue($method->isPublic());
        self::assertFalse($method->isStatic());
        self::assertSame(0, $method->getNumberOfParameters());

        // `object` lets each implementation narrow the type to the class of the library it wraps
        $returnType = $method->getReturnType();
        self::assertInstanceOf(ReflectionNamedType::class, $returnType);
        self::assertSame('object', $returnType->getName());
        self::assertFalse($returnType->allowsNull());
    }

    public function testGetOriginalClientReturnsTheWrappedClient(): void
    {
        $wrapped = new stdClass();

        $client = $this->createMock(SearchClientInterface::class);
        $client->method('getOriginalClient')->willReturn($wrapped);

        self::assertSame($wrapped, $client->getOriginalClient());
    }
}
