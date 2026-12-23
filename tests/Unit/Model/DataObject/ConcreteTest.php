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

namespace Pimcore\Tests\Unit\Model\DataObject;

use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Exception\NotFoundException;
use Pimcore\Tests\Support\Test\TestCase;

class ConcreteTest extends TestCase
{
    public function testGetClassThrowsNotFoundForAnObjectWithoutAClassId(): void
    {
        $object = new Concrete();

        $this->expectException(NotFoundException::class);
        $object->getClass();
    }
}
