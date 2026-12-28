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

namespace Pimcore\Tests\Unit\Navigation;

use Codeception\Test\Unit;
use Exception;
use InvalidArgumentException;
use Pimcore\Model\DataObject\Service;
use Pimcore\Navigation\Container;
use Pimcore\Navigation\Page;
use Pimcore\Navigation\Page\Url;
use Throwable;

class PageFactoryTest extends Unit
{
    protected function setUp(): void
    {
        PageFactoryForeignClass::$constructed = false;
    }

    public function testFactoryRejectsNonPageTypeBeforeConstruction(): void
    {
        try {
            Page::factory(['type' => PageFactoryForeignClass::class]);
            $this->fail('Exception expected');
        } catch (Exception) {
        }

        $this->assertFalse(PageFactoryForeignClass::$constructed);
    }

    public function testContainerAddPageRejectsNonPageTypeBeforeConstruction(): void
    {
        $container = new Container();

        try {
            $container->addPage(['type' => PageFactoryForeignClass::class]);
            $this->fail('Exception expected');
        } catch (Exception) {
        }

        $this->assertFalse(PageFactoryForeignClass::$constructed);
    }

    public function testContainerAddPagesRejectsNonPageTypeBeforeConstruction(): void
    {
        $container = new Container();

        try {
            $container->addPages([['type' => PageFactoryForeignClass::class]]);
            $this->fail('Exception expected');
        } catch (Exception) {
        }

        $this->assertFalse(PageFactoryForeignClass::$constructed);
    }

    public function testFactoryStillCreatesValidPages(): void
    {
        $this->assertInstanceOf(Url::class, Page::factory(['type' => 'uri', 'uri' => '/x']));
        $this->assertInstanceOf(Url::class, Page::factory(['type' => 'URI', 'uri' => '/x']));
        $this->assertInstanceOf(Url::class, Page::factory(['type' => Url::class, 'uri' => '/x']));
        $this->assertInstanceOf(Url::class, Page::factory(['type' => '\\' . Url::class, 'uri' => '/x']));
        $this->assertInstanceOf(Url::class, Page::factory(['uri' => '/x']));
    }

    public function testSelectOptionsRejectsNonConcreteClassBeforeConstruction(): void
    {
        try {
            Service::getOptionsForSelectField(PageFactoryForeignClass::class, 'foo');
            $this->fail('Exception expected');
        } catch (Throwable $e) {
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
        }

        $this->assertFalse(PageFactoryForeignClass::$constructed);
    }
}

class PageFactoryForeignClass
{
    public static bool $constructed = false;

    public function __construct(mixed $options = null)
    {
        self::$constructed = true;
    }
}
