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

namespace Pimcore\Tests\Unit\Model\DataObject\ClassDefinition\Data;

use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\Objectbrick\Definition;
use Pimcore\Tests\Support\Test\TestCase;

class ObjectbricksTest extends TestCase
{
    protected function tearDown(): void
    {
        RuntimeCache::set('objectbrick_known', null);
        parent::tearDown();
    }

    public function testSetAllowedTypesRemovesConsecutiveUnknownTypes(): void
    {
        $field = new Objectbricks();
        $field->setAllowedTypes(['unknownA', 'unknownB']);
        $this->assertSame([], $field->getAllowedTypes());
    }

    public function testSetAllowedTypesKeepsOnlyKnownTypes(): void
    {
        RuntimeCache::set('objectbrick_known', new Definition());
        $field = new Objectbricks();
        $field->setAllowedTypes(['unknownA', 'known', 'unknownB', 'unknownC']);
        $this->assertSame(['known'], $field->getAllowedTypes());
    }

    public function testSetAllowedTypesAcceptsStringAndNull(): void
    {
        RuntimeCache::set('objectbrick_known', new Definition());
        $field = new Objectbricks();
        $field->setAllowedTypes('known');
        $this->assertSame(['known'], $field->getAllowedTypes());
        $field->setAllowedTypes(null);
        $this->assertSame([], $field->getAllowedTypes());
    }
}
