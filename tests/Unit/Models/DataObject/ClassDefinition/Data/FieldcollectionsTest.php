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
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\Fieldcollection\Definition;
use Pimcore\Tests\Support\Test\TestCase;
use ReflectionProperty;

class FieldcollectionsTest extends TestCase
{
    protected function tearDown(): void
    {
        RuntimeCache::set('fieldcollection_known', null);
        parent::tearDown();
    }

    private function withAllowedTypes(array $types): Fieldcollections
    {
        $field = new Fieldcollections();
        $field->setName('items');
        (new ReflectionProperty(Fieldcollections::class, 'allowedTypes'))->setValue($field, $types);

        return $field;
    }

    public function testGetterDocblockStaysClosedOnce(): void
    {
        $field = $this->withAllowedTypes(['a*/b', 'c/**d', 'e//f']);
        $code = $field->getGetterCode(new Definition());

        $end = strpos($code, "*/\n");
        $this->assertNotFalse($end);
        $docblock = substr($code, 0, $end);
        $this->assertStringNotContainsString('*/', $docblock);
        $this->assertSame(1, substr_count($docblock, '/**'));
        $this->assertStringStartsWith("*/\npublic function getItems()", substr($code, $end));
    }

    public function testGetterDocblockForNormalTypeIsUnchanged(): void
    {
        $code = $this->withAllowedTypes(['myType'])->getGetterCode(new Definition());

        $this->assertStringContainsString(
            "* @return \\Pimcore\\Model\\DataObject\\Fieldcollection<\\Pimcore\\Model\\DataObject\\Fieldcollection\\Data\\MyType>|null\n",
            $code
        );
    }

    public function testSetAllowedTypesRemovesConsecutiveUnknownTypes(): void
    {
        $field = new Fieldcollections();
        $field->setAllowedTypes(['unknownA', 'unknownB']);
        $this->assertSame([], $field->getAllowedTypes());
    }

    public function testSetAllowedTypesKeepsOnlyKnownTypes(): void
    {
        RuntimeCache::set('fieldcollection_known', new Definition());
        $field = new Fieldcollections();
        $field->setAllowedTypes(['unknownA', 'known', 'unknownB', 'unknownC']);
        $this->assertSame(['known'], $field->getAllowedTypes());
    }

    public function testSetAllowedTypesAcceptsStringAndNull(): void
    {
        RuntimeCache::set('fieldcollection_known', new Definition());
        $field = new Fieldcollections();
        $field->setAllowedTypes('known');
        $this->assertSame(['known'], $field->getAllowedTypes());
        $field->setAllowedTypes(null);
        $this->assertSame([], $field->getAllowedTypes());
    }
}
