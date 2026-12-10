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

namespace Pimcore\Tests\Model\DataType\ClassificationStore;

use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Country;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\MultiValue;
use Pimcore\Model\DataObject\Classificationstore\Service;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

class ServiceTest extends ModelTestCase
{
    private const KEY_NAME = 'wrapped_key';

    /**
     * Classification store key names are labels referenced by keyId — unlike class field
     * names they never reach generated PHP classes or DDL, so names that are not valid
     * identifiers (e.g. "Voltage Type") must keep resolving to a field definition.
     */
    public function testFieldDefinitionAcceptsKeyNamesThatAreNotValidIdentifiers(): void
    {
        $definition = Service::getFieldDefinitionFromJson(
            ['fieldtype' => 'input', 'name' => 'Voltage Type'],
            'input'
        );

        $this->assertInstanceOf(Input::class, $definition);
        $this->assertSame('Voltage Type', $definition->getName());
    }

    /**
     * The key dialog writes the delegate without a name - the wrapper owns it - so the rebuilt
     * delegate has to take the wrapper's, or every reader that uses it as the field name breaks.
     */
    public function testMultiValueDelegateTakesTheKeyNameWhenItsBlobCarriesNone(): void
    {
        $definition = $this->buildWrapper('multiValue', 'country');

        $this->assertInstanceOf(MultiValue::class, $definition);
        $delegate = $definition->getDelegate();
        $this->assertInstanceOf(Country::class, $delegate);
        $this->assertSame(self::KEY_NAME, $delegate->getName());
    }

    /**
     * The same rebuild, for the other wrapper: an `encryptedField<country>` key fails on the
     * `string $fieldname` of Select::enrichLayoutDefinition() while its delegate has no name.
     */
    public function testEncryptedFieldDelegateTakesTheKeyNameWhenItsBlobCarriesNone(): void
    {
        $definition = $this->buildWrapper('encryptedField', 'country');

        $this->assertInstanceOf(EncryptedField::class, $definition);
        $delegate = $definition->getDelegate();
        $this->assertInstanceOf(Country::class, $delegate);
        $this->assertSame(self::KEY_NAME, $delegate->getName());
    }

    /**
     * Consecutive wrappers are rebuilt through the recursion, so the name reaches the innermost one.
     */
    public function testTheNameReachesTheDelegateOfANestedWrapper(): void
    {
        $definition = Service::getFieldDefinitionFromJson(
            [
                'fieldtype' => 'multiValue',
                'name' => self::KEY_NAME,
                'delegateDatatype' => 'encryptedField',
                'delegate' => [
                    'fieldtype' => 'encryptedField',
                    'delegateDatatype' => 'country',
                    'delegate' => ['fieldtype' => 'country', 'datatype' => 'data'],
                ],
            ],
            'multiValue'
        );

        $this->assertInstanceOf(MultiValue::class, $definition);
        $inner = $definition->getDelegate();
        $this->assertInstanceOf(EncryptedField::class, $inner);
        $this->assertSame(self::KEY_NAME, $inner->getName());
        $this->assertSame(self::KEY_NAME, $inner->getDelegate()?->getName());
    }

    /**
     * A delegate blob that does carry a name keeps it: older keys were stored that way.
     */
    public function testDelegateKeepsItsOwnNameWhenItsBlobCarriesOne(): void
    {
        $definition = Service::getFieldDefinitionFromJson(
            [
                'fieldtype' => 'multiValue',
                'name' => self::KEY_NAME,
                'delegateDatatype' => 'country',
                'delegate' => ['fieldtype' => 'country', 'datatype' => 'data', 'name' => 'its_own_name'],
            ],
            'multiValue'
        );

        $this->assertInstanceOf(MultiValue::class, $definition);
        $this->assertSame('its_own_name', $definition->getDelegate()?->getName());
    }

    /**
     * A name alone is not a definition: an empty delegate blob still leaves a delegate-less wrapper.
     */
    public function testAnEmptyDelegateBlobStaysDelegateLess(): void
    {
        $definition = Service::getFieldDefinitionFromJson(
            [
                'fieldtype' => 'multiValue',
                'name' => self::KEY_NAME,
                'delegateDatatype' => 'country',
                'delegate' => [],
            ],
            'multiValue'
        );

        $this->assertInstanceOf(MultiValue::class, $definition);
        $this->assertNull($definition->getDelegate());
    }

    /**
     * The SAVE path of the defect: the metadata an advanced relation builds carries the
     * delegate's name as its fieldname, and ElementMetadata::getFieldname() is declared `string`.
     */
    public function testAdvancedManyToManyRelationInAMultiValueSavesUnderTheKeyName(): void
    {
        $object = TestHelper::createEmptyObject();
        $definition = $this->buildWrapper('multiValue', 'advancedManyToManyRelation', ['columns' => []])->getDelegate();
        $this->assertInstanceOf(AdvancedManyToManyRelation::class, $definition);

        $value = $definition->getDataFromEditmode(
            [['type' => 'object', 'id' => $object->getId()]],
            $object
        );

        $this->assertCount(1, $value);
        $this->assertInstanceOf(ElementMetadata::class, $value[0]);
        $this->assertSame(self::KEY_NAME, $definition->normalize($value)[0]['fieldname']);
    }

    /**
     * The READ path of the defect: every entry marks its owner dirty through the delegate's name,
     * and DirtyIndicatorInterface::markFieldDirty() is declared `string` - which is why an object
     * holding such a value could not be opened again.
     */
    public function testAdvancedManyToManyRelationInAMultiValueReadsBackUnderTheKeyName(): void
    {
        $object = TestHelper::createEmptyObject();
        $definition = $this->buildWrapper('multiValue', 'advancedManyToManyRelation', ['columns' => []])->getDelegate();
        $this->assertInstanceOf(AdvancedManyToManyRelation::class, $definition);

        $denormalized = $definition->denormalize(
            [$this->storedRelationEntry($object->getId())],
            ['object' => $object]
        );

        $this->assertCount(1, $denormalized);
        $this->assertInstanceOf(ElementMetadata::class, $denormalized[0]);
        $this->assertSame(self::KEY_NAME, $denormalized[0]->_getOwnerFieldname());
    }

    /**
     * The object flavour, whose getFieldname() is nullable: it stored `fieldname: null` without
     * throwing, and broke on the same owner field name when the object was read again.
     */
    public function testAdvancedManyToManyObjectRelationInAMultiValueKeepsTheKeyName(): void
    {
        $object = TestHelper::createEmptyObject();
        $definition = $this->buildWrapper('multiValue', 'advancedManyToManyObjectRelation', ['columns' => []])->getDelegate();
        $this->assertInstanceOf(AdvancedManyToManyObjectRelation::class, $definition);

        $denormalized = $definition->denormalize(
            [$this->storedRelationEntry($object->getId())],
            ['object' => $object]
        );

        $this->assertCount(1, $denormalized);
        $this->assertInstanceOf(ObjectMetadata::class, $denormalized[0]);
        $this->assertSame(self::KEY_NAME, $denormalized[0]->_getOwnerFieldname());
        $this->assertSame(self::KEY_NAME, $definition->normalize($denormalized)[0]['fieldname']);
    }

    /**
     * One stored entry of an advanced relation, as a healthy save writes it.
     *
     * @return array<string, mixed>
     */
    private function storedRelationEntry(int $objectId): array
    {
        return [
            'element' => ['type' => 'object', 'id' => $objectId],
            'fieldname' => self::KEY_NAME,
            'columns' => [],
            'data' => [],
        ];
    }

    /**
     * A wrapper key the way the key dialog stores one: the delegate blob carries no name.
     *
     * @param array<string, mixed> $delegateMembers
     */
    private function buildWrapper(
        string $wrapperType,
        string $delegateType,
        array $delegateMembers = []
    ): EncryptedField|MultiValue {
        $definition = Service::getFieldDefinitionFromJson(
            [
                'fieldtype' => $wrapperType,
                'name' => self::KEY_NAME,
                'delegateDatatype' => $delegateType,
                'delegate' => ['fieldtype' => $delegateType, 'datatype' => 'data'] + $delegateMembers,
            ],
            $wrapperType
        );

        $this->assertInstanceOf($wrapperType === 'multiValue' ? MultiValue::class : EncryptedField::class, $definition);

        return $definition;
    }
}
