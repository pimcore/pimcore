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

namespace Pimcore\Tests\Model\DataObject;

use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\Data\QuantityValue;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\DefaultValueTest;
use Pimcore\Model\DataObject\FieldcollectionDefaultValue;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\Version;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * Regression tests for pimcore/pimcore#6359 and pimcore/pimcore#9078
 *
 * @group model.dataobject.fieldcollection
 */
class FieldcollectionDefaultValueTest extends ModelTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        TestHelper::cleanUp();
    }

    public function tearDown(): void
    {
        TestHelper::cleanUp();
        parent::tearDown();
    }

    protected function setUpTestClasses(): void
    {
        $this->tester->setupFieldcollection_DefaultValueTest();
        $this->tester->setupPimcoreClass_FieldcollectionDefaultValue();
    }

    public function testNewItemOnANewObjectGetsTheDefaults(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $this->assertDefaultsApplied($this->reload($object)->getItems()->get(0), 0);
    }

    public function testNewItemOnAnExistingObjectGetsTheDefaults(): void
    {
        $storedItem = new DefaultValueTest();
        $storedItem->setPlainInput('stored');
        $object = $this->createObject($storedItem);
        $object->save();

        $object = $this->reload($object);
        $object->getItems()->add(new DefaultValueTest());
        $object->save();

        $object = $this->reload($object);
        $this->assertSame('stored', $object->getItems()->get(0)->getPlainInput());
        $this->assertDefaultsApplied($object->getItems()->get(1), 1);
    }

    public function testValueSetInCodeIsKept(): void
    {
        $item = new DefaultValueTest();
        $item->setInputWithDefault('set');
        $item->setInputWithGenerator('set');
        $item->setLinputWithDefault('set', 'en');
        $object = $this->createObject($item);
        $object->save();

        $item = $this->reload($object)->getItems()->get(0);
        $this->assertSame('set', $item->getInputWithDefault());
        $this->assertSame('set', $item->getInputWithGenerator());
        $this->assertSame('set', $item->getLinputWithDefault('en'));
    }

    public function testEmptiedFieldOfAStoredItemStaysEmpty(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $object = $this->reload($object);
        $this->emptyFields($object->getItems()->get(0));
        $object->save();

        $this->assertFieldsEmpty($this->reload($object)->getItems()->get(0));
    }

    public function testEmptiedFieldStaysEmptyOnTheNextSaveOfTheSameObject(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $this->emptyFields($object->getItems()->get(0));
        $object->save();

        $this->assertFieldsEmpty($this->reload($object)->getItems()->get(0));
    }

    public function testEmptiedFieldStaysEmptyWhenTheItemMoves(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $object = $this->reload($object);
        $this->emptyFields($object->getItems()->get(0));
        $object->save();

        // a new item in front moves the stored one to index 1
        $object = $this->reload($object);
        $object->getItems()->setItems([new DefaultValueTest(), ...$object->getItems()->getItems()]);
        $object->save();

        $object = $this->reload($object);
        $this->assertDefaultsApplied($object->getItems()->get(0), 0);
        $this->assertFieldsEmpty($object->getItems()->get(1));
    }

    public function testEmptiedFieldStaysEmptyWhenAVersionIsRestored(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $object = $this->reload($object);
        $this->emptyFields($object->getItems()->get(0));
        $object->save();
        $emptiedVersionId = $object->getLatestVersion(null, true)?->getId();
        $this->assertNotNull($emptiedVersionId);

        $object = $this->reload($object);
        $object->getItems()->get(0)->setInputWithDefault('changed');
        $object->save();

        Version::getById($emptiedVersionId)->loadData()->save();

        $this->assertFieldsEmpty($this->reload($object)->getItems()->get(0));
    }

    public function testNewItemOfADraftGetsTheDefaultsWhenItIsPublished(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $object = $this->reload($object);
        $object->getItems()->add(new DefaultValueTest());
        $draftVersion = $object->saveVersion();
        $this->assertNotNull($draftVersion);

        Version::getById($draftVersion->getId())->loadData()->save();

        $this->assertDefaultsApplied($this->reload($object)->getItems()->get(1), 1);
    }

    public function testLocalizedFieldWithSeveralColumnsGetsTheDefaultOnlyOnce(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $object = $this->reload($object);
        $item = $object->getItems()->get(0);
        $this->assertInstanceOf(DefaultValueTest::class, $item);
        $this->assertInstanceOf(QuantityValue::class, $item->getLquantityWithDefault('en'));
        $this->assertEquals(5, $item->getLquantityWithDefault('en')->getValue());

        $item->setLquantityWithDefault(null, 'en');
        $object->save();

        $this->assertNull($this->reload($object)->getItems()->get(0)->getLquantityWithDefault('en'));
    }

    public function testMandatoryFieldWithADefaultDoesNotBlockANewItem(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->setOmitMandatoryCheck(false);
        $object->save();

        $object = $this->reload($object);
        $this->assertSame('default', $object->getItems()->get(0)->getMandatoryInputWithDefault());

        $object->getItems()->add(new DefaultValueTest());
        $object->setOmitMandatoryCheck(false);
        $object->save();

        $this->assertSame('default', $this->reload($object)->getItems()->get(1)->getMandatoryInputWithDefault());
    }

    public function testMandatoryFieldWithADefaultIsStillCheckedOnAStoredItem(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();

        $object = $this->reload($object);
        $object->getItems()->get(0)->setMandatoryInputWithDefault(null);
        $object->setOmitMandatoryCheck(false);

        $this->expectException(ValidationException::class);
        $object->save();
    }

    public function testEditmodeItemAtItsOriginalIndexKeepsTheStoredState(): void
    {
        $object = $this->createObject(new DefaultValueTest());
        $object->save();
        $object = $this->reload($object);

        $fieldDefinition = $object->getClass()->getFieldDefinition('items');
        $this->assertInstanceOf(Fieldcollections::class, $fieldDefinition);

        $collection = $fieldDefinition->getDataFromEditmode([
            ['type' => 'DefaultValueTest', 'oIndex' => 0, 'data' => []],
            ['type' => 'DefaultValueTest', 'data' => []],
        ], $object);

        $this->assertTrue($collection->get(0)->isStored());
        $this->assertFalse($collection->get(1)->isStored());
    }

    private function createObject(DefaultValueTest ...$items): FieldcollectionDefaultValue
    {
        $object = new FieldcollectionDefaultValue();
        $object->setParentId(1);
        $object->setKey('fieldcollection-default-value-' . uniqid());
        $object->setPublished(true);
        $object->setItems(new Fieldcollection($items));

        return $object;
    }

    private function reload(FieldcollectionDefaultValue $object): FieldcollectionDefaultValue
    {
        $reloaded = DataObject::getById($object->getId(), ['force' => true]);
        $this->assertInstanceOf(FieldcollectionDefaultValue::class, $reloaded);

        return $reloaded;
    }

    private function emptyFields(?DefaultValueTest $item): void
    {
        $this->assertInstanceOf(DefaultValueTest::class, $item);
        $item->setInputWithDefault(null);
        $item->setInputWithGenerator(null);
        $item->setNumericWithZeroDefault(null);
        $item->setLinputWithDefault(null, 'en');
    }

    private function assertDefaultsApplied(?DefaultValueTest $item, int $index): void
    {
        $this->assertInstanceOf(DefaultValueTest::class, $item);
        $this->assertNull($item->getPlainInput());
        $this->assertSame('default', $item->getInputWithDefault());
        $this->assertSame('generated:fieldcollection:items:' . $index, $item->getInputWithGenerator());
        $this->assertNotNull($item->getNumericWithZeroDefault());
        $this->assertEquals(0, $item->getNumericWithZeroDefault());
        $this->assertSame('ldefault', $item->getLinputWithDefault('en'));
        $this->assertTrue($item->isStored());
    }

    private function assertFieldsEmpty(?DefaultValueTest $item): void
    {
        $this->assertInstanceOf(DefaultValueTest::class, $item);
        $this->assertNull($item->getInputWithDefault());
        $this->assertNull($item->getInputWithGenerator());
        $this->assertNull($item->getNumericWithZeroDefault());
        $this->assertNull($item->getLinputWithDefault('en'));
    }
}
