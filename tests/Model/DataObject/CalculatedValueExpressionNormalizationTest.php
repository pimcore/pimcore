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

use Carbon\Carbon;
use Pimcore;
use Pimcore\Helper\SymfonyExpression\CalculatedValueExpressionEvaluator;
use Pimcore\Model\DataObject\Data\CalculatedValue;
use Pimcore\Model\DataObject\Data\Geobounds;
use Pimcore\Model\DataObject\Data\GeoCoordinates;
use Pimcore\Model\DataObject\Data\Hotspotimage;
use Pimcore\Model\DataObject\Data\Link;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\DataObject\Data\QuantityValue;
use Pimcore\Model\DataObject\Data\RgbaColor;
use Pimcore\Model\DataObject\Data\StructuredTable;
use Pimcore\Model\DataObject\Data\UrlSlug;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\Unittestfieldcollection;
use Pimcore\Model\DataObject\Objectbrick;
use Pimcore\Model\DataObject\Objectbrick\Data\UnittestBrick;
use Pimcore\Model\DataObject\QuantityValue\Unit;
use Pimcore\Model\DataObject\Unittest;
use Pimcore\Model\Element\AbstractElement;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * Calculated value expressions read normalized arrays, never live objects: `object['price']` is the normalized
 * value of the field, read through its regular getter.
 *
 * @group model.dataobject.calculatedvalue
 */
class CalculatedValueExpressionNormalizationTest extends ModelTestCase
{
    private CalculatedValueExpressionEvaluator $evaluator;

    private Unittest $object;

    private Unittest $related;

    private Unit $unit;

    public function setUp(): void
    {
        parent::setUp();
        TestHelper::cleanUp();

        $this->evaluator = Pimcore::getContainer()->get(CalculatedValueExpressionEvaluator::class);
        $this->object = $this->createObject();
    }

    public function tearDown(): void
    {
        TestHelper::cleanUp();
        $this->unit->delete();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function expressionProvider(): iterable
    {
        yield 'field' => ['object["input"]', 'compat'];
        yield 'concatenation' => ['object["input"] ~ " " ~ object["key"]', 'compat compat-object'];
        yield 'ternary' => ['object["input"] != "" ? "yes" : "no"', 'yes'];
        yield 'localized field of the current language' => ['object["linput"]', 'english'];
        yield 'localized field of an explicit language' => ['object["localizedfields"]["en"]["linput"]', 'english'];
        yield 'localized field of a language without a value' => ['object["localizedfields"]["de"]["linput"]', null];
        yield 'system fields' => ['object["key"] ~ object["fullPath"]', 'compat-object/compat-object'];
        yield 'id' => ['object["id"] > 0', true];
        yield 'class name' => ['object["className"]', 'unittest'];
        yield 'published' => ['object["published"]', true];
        yield 'parent id' => ['object["parentId"]', 1];
        yield 'creation date' => ['object["creationDate"] > 0 and object["modificationDate"] >= object["creationDate"]', true];
        yield 'empty relation' => ['object["lazyHref"]', null];
        yield 'null coalescing on an empty relation' => ['object["lazyHref"]["id"] ?? "none"', 'none'];
        yield 'date is a timestamp' => ['object["date"]', 1767312000];
        yield 'quantity value' => ['object["quantityValue"]["value"]', 10.0];
        yield 'quantity value unit' => ['object["quantityValue"]["unitId"] != ""', true];
        yield 'link href' => ['object["link"]["direct"]', 'https://example.com'];
        yield 'link text' => ['object["link"]["text"]', 'Example'];
        yield 'rgba color' => ['object["rgbaColor"]["r"]', 255];
        yield 'geopoint' => ['object["point"]["latitude"]', 48.2];
        yield 'geobounds' => ['object["bounds"]["northEast"]["longitude"]', 16.4];
        yield 'many-to-many relation' => ['object["objects"][0]["type"]', 'object'];
        yield 'relation metadata element' => ['object["objectswithmetadata"][0]["element"]["type"]', 'object'];
        yield 'relation metadata column' => ['object["objectswithmetadata"][0]["data"]["meta1"]', 'm1'];
        yield 'multiselect' => ['"b" in object["multiselect"]', true];
        yield 'structured table' => ['object["structuredtable"]["row1"]["col2"]', 'cell'];
        yield 'url slug' => ['object["urlSlug"][0]["slug"]', '/compat-slug'];
        yield 'hotspot image' => ['object["hotspotimage"]["image"]["type"]', 'asset'];
        yield 'object brick' => ['object["mybricks"]["unittestBrick"]["brickinput"]', 'brick'];
        yield 'fieldcollection item' => ['object["fieldcollection"][0]["fieldinput1"]', 'item'];
        yield 'fieldcollection item type' => ['object["fieldcollection"][0]["type"]', 'unittestfieldcollection'];
        yield 'another calculated value' => ['object["calculatedValueExpression"]', ' some calc'];
        yield 'calculated value data' => ['data["fieldname"]', 'calculatedValueExpression'];
        yield 'functions' => ['max(1, 2)', 2];
    }

    /**
     * @dataProvider expressionProvider
     */
    public function testExpression(string $expression, mixed $expected): void
    {
        $this->assertSame($expected, $this->evaluate($expression));
    }

    public function testRelationReferencesTheRelatedElement(): void
    {
        $this->assertSame(
            ['type' => 'object', 'id' => $this->related->getId()],
            $this->evaluate('object["href"]')
        );
    }

    public function testNothingButPlainValuesIsReachable(): void
    {
        foreach (['input', 'date', 'quantityValue', 'link', 'href', 'objects', 'objectswithmetadata', 'hotspotimage',
            'mybricks', 'fieldcollection', 'localizedfields', 'structuredtable'] as $field) {
            $value = $this->evaluateToArray($field);
            array_walk_recursive(
                $value,
                fn (mixed $item) => $this->assertTrue($item === null || is_scalar($item), $field)
            );
        }
    }

    public function testFieldGetterOverriddenByAnApplicationModel(): void
    {
        $object = new class() extends Unittest {
            public function getInput(): ?string
            {
                return 'overridden:' . parent::getInput();
            }
        };
        $object->setInput('compat');

        $this->assertSame('overridden:compat', $this->evaluator->evaluate('object["input"]', $object));
    }

    public function testOnlyTheReferencedFieldsAreRead(): void
    {
        $object = new class() extends Unittest {
            /** @var list<string> */
            public array $reads = [];

            public function getInput(): ?string
            {
                $this->reads[] = 'input';

                return parent::getInput();
            }

            public function getDate(): ?Carbon
            {
                $this->reads[] = 'date';

                return parent::getDate();
            }

            public function getHref(): ?AbstractElement
            {
                $this->reads[] = 'href';

                return parent::getHref();
            }

            public function getFieldcollection(): ?Fieldcollection
            {
                $this->reads[] = 'fieldcollection';

                return parent::getFieldcollection();
            }

            public function getMybricks(): ?Objectbrick
            {
                $this->reads[] = 'mybricks';

                return parent::getMybricks();
            }
        };
        $object->setInput('only this');

        $this->assertSame('only this', $this->evaluator->evaluate('object["input"] ~ ""', $object));
        $this->assertSame(['input'], $object->reads);
    }

    public function testUnknownFieldIsRejected(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('The field "doesNotExist" does not exist in class "unittest"');
        $this->evaluate('object["doesNotExist"]');
    }

    public function testCalculatedFieldGetterUsesTheExpression(): void
    {
        $this->object->setFirstname('First');

        // calculatedValueExpression is defined as: object['firstname'] ~ ' some calc'
        $this->assertSame('First some calc', $this->object->getCalculatedValueExpression());
        // calculatedValueDependent is defined as: object['calculatedValue'] ~ ' dependent'
        $this->assertStringEndsWith(' dependent', $this->object->getCalculatedValueDependent());
    }

    public function testConstantIsNotAvailable(): void
    {
        $this->assertStringContainsString(
            '`constant` function not available',
            $this->object->getCalculatedValueExpressionConstant()
        );
    }

    private function createObject(): Unittest
    {
        $this->unit = Unit::create(['abbreviation' => 'cmx', 'longname' => 'compat centimeter']);
        $this->unit->save();

        /** @var Unittest $related */
        $related = TestHelper::createEmptyObject('', false);
        $related->setKey('compat-related');
        $related->setInput('related input');
        $related->save();
        $this->related = $related;

        $link = new Link();
        $link->setLinktype('direct');
        $link->setDirect('https://example.com');
        $link->setText('Example');

        $metadata = new ObjectMetadata('objectswithmetadata', ['meta1', 'meta2'], $related);
        $metadata->setMeta1('m1');

        /** @var Unittest $object */
        $object = TestHelper::createEmptyObject('', false);
        $object->setKey('compat-object');
        $object->setInput('compat');
        $object->setLinput('english', 'en');
        $object->setDate(new Carbon('2026-01-02', 'UTC'));
        $object->setQuantityValue(new QuantityValue(10, $this->unit->getId()));
        $object->setLink($link);
        $object->setRgbaColor(new RgbaColor(255, 0, 0, 255));
        $object->setPoint(new GeoCoordinates(48.2, 16.3));
        $object->setBounds(new Geobounds(new GeoCoordinates(48.3, 16.4), new GeoCoordinates(48.1, 16.2)));
        $object->setHref($related);
        $object->setObjects([$related]);
        $object->setObjectswithmetadata([$metadata]);
        $object->setMultiselect(['a', 'b']);
        $object->setStructuredtable(new StructuredTable([
            'row1' => ['col1' => 1, 'col2' => 'cell'],
            'row2' => ['col1' => 2, 'col2' => ''],
            'row3' => ['col1' => 3, 'col2' => ''],
        ]));
        $object->setUrlSlug([new UrlSlug('/compat-slug')]);
        $object->setHotspotimage(new Hotspotimage(TestHelper::createImageAsset()));

        $brick = new UnittestBrick($object);
        $brick->setBrickinput('brick');
        $object->getMybricks()->setUnittestBrick($brick);

        $item = new Unittestfieldcollection();
        $item->setFieldinput1('item');
        $object->setFieldcollection(new Fieldcollection([$item]));

        $object->save();

        return $object;
    }

    private function evaluate(string $expression): mixed
    {
        $data = new CalculatedValue('calculatedValueExpression');
        $data->setContextualData('object', null, null, null);

        return $this->evaluator->evaluate($expression, $this->object, $data);
    }

    /**
     * @return array<mixed>
     */
    private function evaluateToArray(string $field): array
    {
        $value = $this->evaluator->evaluate('object["' . $field . '"]', $this->object);

        return is_array($value) ? $value : [$value];
    }
}
