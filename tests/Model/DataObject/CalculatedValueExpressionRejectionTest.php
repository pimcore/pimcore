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

use Pimcore\Model\DataObject\ClassDefinition\Data\CalculatedValue as CalculatedValueDefinition;
use Pimcore\Model\DataObject\Data\CalculatedValue;
use Pimcore\Model\DataObject\Service;
use Pimcore\Model\DataObject\Unittest;
use Pimcore\Model\Element\Note\Listing as NoteListing;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * Calculated value expressions are evaluated on every read of the object, so they must only be able to read
 * values - never reach the database connection, run SQL built from expression input, or persist anything. An
 * expression only ever sees normalized arrays, and the shapes that needed a live object are rejected before
 * anything is evaluated: the calculated field shows the error message instead of a value.
 *
 * @group model.dataobject.calculatedvalue
 */
class CalculatedValueExpressionRejectionTest extends ModelTestCase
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function formerBypassProvider(): iterable
    {
        yield 'dao' => ['object.getDao().db'];
        yield 'resource' => ['object.getResource()'];
        yield 'dao via getObjectVar' => ['object.getObjectVar("dao")'];
        yield 'dao via getValueForFieldName' => ['object.getValueForFieldName("dao")'];
        yield 'static getList with SQL condition' => ['object.getList({"condition": "1=1"})'];
        yield 'static getById' => ['object.getById(1)'];
        yield 'SQL via getRelationData' => ['object.getRelationData("objects", true, "1")'];
        yield 'class definition' => ['object.getClass()'];
        yield 'children listing' => ['object.getChildren()'];
        yield 'save' => ['object.save()'];
        yield 'delete' => ['object.delete()'];
        yield 'setter' => ['object.setInput("changed")'];
        yield 'dao of a related object' => ['object["href"].getDao()'];
        yield 'brick owner object' => ['object["mybricks"].getUnittestBrick().getObject()'];
        yield 'asset thumbnail' => ['object["hotspotimage"]["image"].getThumbnail("x")'];
        yield 'data key definition' => ['data.getKeyDefinition()'];
        yield 'property access' => ['object.dao'];
        yield 'original returned by max()' => ['max(object["hotspotimage"], object["hotspotimage"]).getThumbnail("x")'];
        yield 'direct __call to delete' => ['object.__call("delete", [])'];
        yield 'whole object' => ['max(object, object)'];
        yield 'dynamic key' => ['object[data["fieldname"]]'];
    }

    /**
     * @dataProvider formerBypassProvider
     */
    public function testFieldShowsTheErrorInsteadOfAValue(string $expression): void
    {
        $object = $this->createObject();
        $inputBefore = $object->getInput();

        $result = Service::getCalculatedFieldValue($object, $this->createContext($expression));

        $this->assertIsString($result);
        $this->assertNotSame('', $result);
        $this->assertMatchesRegularExpression('/not available|only available|constant key/', $result);
        $this->assertSame($inputBefore, $object->getInput());
        $this->assertNotNull(Unittest::getById($object->getId(), ['force' => true]));
    }

    public function testEditModeShowsTheErrorToo(): void
    {
        $object = $this->createObject();

        $result = Service::getCalculatedFieldValueForEditMode(
            $object,
            [],
            $this->createContext('object.getDao()')
        );

        $this->assertStringContainsString('not available', (string) $result);
    }

    public function testAnAllowedExpressionStillWorks(): void
    {
        $object = $this->createObject();

        $this->assertSame(
            'sandbox!',
            Service::getCalculatedFieldValue($object, $this->createContext('object["input"] ~ "!"'))
        );
    }

    public function testConsentEditmodeConversionCannotPersistNotes(): void
    {
        $object = $this->createObject();
        $notesBefore = $this->countNotes($object);

        $result = Service::getCalculatedFieldValue($object, $this->createContext(
            'object.getClass().getFieldDefinition("consent").getDataFromEditmode(true, object)'
        ));

        $this->assertStringContainsString('not available', (string) $result);
        $this->assertSame($notesBefore, $this->countNotes($object));
    }

    private function createObject(): Unittest
    {
        $related = TestHelper::createEmptyObject('related');

        /** @var Unittest $object */
        $object = TestHelper::createEmptyObject('', false);
        $object->setInput('sandbox');
        $object->setHref($related);
        $object->save();

        return $object;
    }

    private function createContext(string $expression): CalculatedValue
    {
        $fd = new CalculatedValueDefinition();
        $fd->setName('rejectionTest');
        $fd->setCalculatorType(CalculatedValueDefinition::CALCULATOR_TYPE_EXPRESSION);
        $fd->setCalculatorExpression($expression);

        $data = new CalculatedValue('rejectionTest');
        // pass the field definition as key definition so that no class definition lookup is needed
        $data->setContextualData('object', null, null, null, null, null, $fd);

        return $data;
    }

    private function countNotes(Unittest $object): int
    {
        $list = new NoteListing();
        $list->setCondition('cid = ? AND ctype = ?', [$object->getId(), 'object']);

        return $list->getTotalCount();
    }
}
