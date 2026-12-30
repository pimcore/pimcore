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

use Pimcore\Cache\RuntimeCache;
use Pimcore\File;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ReverseObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * The owner class of a reverse relation is selected by its name, but the relation table is
 * addressed by the class id. Class definition editors send the field back with the new name and
 * without an id (new field) or with the id of the previous owner class (changed field), so saving
 * the class definition has to bring the id in line with the name (pimcore/platform-version#957).
 * A deployed definition file can contain the id the owner class has in another installation, so the
 * name also decides when the relation is read.
 *
 * @group model.dataobject.reverseobjectrelation
 */
class ReverseObjectRelationOwnerClassTest extends ModelTestCase
{
    private const BRAND = 'ReverseOwnerBrand';

    private const SUPPLIER = 'ReverseOwnerSupplier';

    private const PRODUCT = 'ReverseOwnerProduct';

    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteClasses();

        foreach ([self::BRAND => 'brandProducts', self::SUPPLIER => 'supplierProducts'] as $name => $field) {
            $relation = new ManyToManyObjectRelation();
            $relation->setName($field);
            $relation->setClasses([['classes' => self::PRODUCT]]);
            $this->createClass($name, $relation);
        }
    }

    protected function tearDown(): void
    {
        TestHelper::cleanUp();
        $this->deleteClasses();

        parent::tearDown();
    }

    public function testANewFieldStoresTheOwnerClassId(): void
    {
        $this->createProductClass(null);

        $this->assertSame($this->classId(self::BRAND), $this->storedField()->ownerClassId);
    }

    public function testChangingTheOwnerClassStoresTheIdOfTheNewClass(): void
    {
        $this->createProductClass($this->classId(self::BRAND));
        $this->saveFieldLikeAnEditor(['ownerClassName' => self::SUPPLIER, 'ownerFieldName' => 'supplierProducts']);

        $field = $this->storedField();
        $this->assertSame(self::SUPPLIER, $field->getOwnerClassName());
        $this->assertSame($this->classId(self::SUPPLIER), $field->ownerClassId);
    }

    public function testTheReverseRelationReadsTheNewOwnerClass(): void
    {
        $this->createProductClass($this->classId(self::BRAND));
        $product = $this->createObject(self::PRODUCT, 'product');
        $brand = $this->createObject(self::BRAND, 'brand', ['brandProducts' => [$product]]);
        $supplier = $this->createObject(self::SUPPLIER, 'supplier', ['supplierProducts' => [$product]]);

        $this->assertSame([$brand->getId()], $this->ownerIds($product), 'precondition: the brand is the owner');

        $this->saveFieldLikeAnEditor(['ownerClassName' => self::SUPPLIER, 'ownerFieldName' => 'supplierProducts']);

        $this->assertSame([$supplier->getId()], $this->ownerIds($product));
    }

    public function testThePreviousOwnerClassCanBeDeleted(): void
    {
        $this->createProductClass($this->classId(self::BRAND));
        $product = $this->createObject(self::PRODUCT, 'product');
        $supplier = $this->createObject(self::SUPPLIER, 'supplier', ['supplierProducts' => [$product]]);

        $this->saveFieldLikeAnEditor(['ownerClassName' => self::SUPPLIER, 'ownerFieldName' => 'supplierProducts']);
        ClassDefinition::getByName(self::BRAND)?->delete();

        $this->assertSame([$supplier->getId()], $this->ownerIds($product));
    }

    /**
     * An owner class which was renamed after the field was configured is only found by its id.
     */
    public function testTheIdIsKeptWhenNoClassHasTheOwnerClassName(): void
    {
        $brandId = $this->classId(self::BRAND);
        $this->createProductClass($brandId);
        $product = $this->createObject(self::PRODUCT, 'product');
        $brand = $this->createObject(self::BRAND, 'brand', ['brandProducts' => [$product]]);

        $this->saveFieldLikeAnEditor(['ownerClassName' => 'ReverseOwnerUnknown']);

        $this->assertSame($brandId, $this->storedField()->ownerClassId);
        $this->assertSame([$brand->getId()], $this->ownerIds($product));
    }

    /**
     * @dataProvider deployedOwnerClassIds
     */
    public function testADeployedDefinitionReadsTheLocalOwnerClass(string $deployedId): void
    {
        $this->createProductClass($this->classId(self::BRAND));
        $product = $this->createObject(self::PRODUCT, 'product');
        $brand = $this->createObject(self::BRAND, 'brand', ['brandProducts' => [$product]]);

        $this->deployProductClass($deployedId);

        $this->assertSame($deployedId, $this->storedField()->ownerClassId, 'precondition: the rebuild keeps the file');
        $this->assertSame([$brand->getId()], $this->ownerIds($product));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function deployedOwnerClassIds(): array
    {
        return [
            'id without a local class' => ['reverseownerremote'],
            'id of another local class' => [strtolower(self::SUPPLIER)],
        ];
    }

    private function createProductClass(?string $ownerClassId): void
    {
        $field = new ReverseObjectRelation();
        $field->setName('owners');
        $field->setOwnerClassName(self::BRAND);
        $field->setOwnerFieldName('brandProducts');
        if ($ownerClassId !== null) {
            $field->setOwnerClassId($ownerClassId);
        }
        $this->createClass(self::PRODUCT, $field);
    }

    private function createClass(string $name, ClassDefinition\Data $field): void
    {
        $panel = new Panel();
        $panel->setName('panel');
        $panel->addChild($field);

        $class = new ClassDefinition();
        $class->setName($name);
        $class->setId(strtolower($name));
        $class->setLayoutDefinitions($panel);
        $class->save();
    }

    /**
     * Class definition editors load the layout as JSON, change single settings of a field and send
     * everything else back as it was.
     *
     * @param array<string, string> $changes
     */
    private function saveFieldLikeAnEditor(array $changes): void
    {
        $class = $this->loadClass(self::PRODUCT);
        $layout = json_decode(json_encode($class->getLayoutDefinitions(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $layout['children'][0] = array_merge($layout['children'][0], $changes);

        $class->setLayoutDefinitions(ClassDefinition\Service::generateLayoutTreeFromArray($layout, true));
        $class->save();
    }

    /**
     * Puts a definition file from another installation in place and rebuilds the class from it, as
     * pimcore:deployment:classes-rebuild does.
     */
    private function deployProductClass(string $ownerClassId): void
    {
        $definitionFile = $this->loadClass(self::PRODUCT)->getDefinitionFile();
        $definition = str_replace(
            "'ownerClassId' => '" . $this->classId(self::BRAND) . "'",
            "'ownerClassId' => '" . $ownerClassId . "'",
            (string) file_get_contents($definitionFile),
            $replacements
        );
        $this->assertSame(1, $replacements);
        File::putPhpFile($definitionFile, $definition);
        ClassDefinition\DefinitionFileCache::clear($definitionFile);

        (new ClassDefinition\ClassDefinitionManager())->dumpClass($this->loadClass(self::PRODUCT), false, true, true);
        ClassDefinition\DefinitionFileCache::clear($definitionFile);
    }

    /**
     * Reads the definition as a new request does, from the stored definition file.
     */
    private function storedField(): ReverseObjectRelation
    {
        $field = $this->loadClass(self::PRODUCT)->getFieldDefinition('owners');
        $this->assertInstanceOf(ReverseObjectRelation::class, $field);

        return $field;
    }

    private function loadClass(string $name): ClassDefinition
    {
        RuntimeCache::clear();
        $class = ClassDefinition::getByName($name);
        $this->assertInstanceOf(ClassDefinition::class, $class);

        return $class;
    }

    private function classId(string $name): string
    {
        return (string) $this->loadClass($name)->getId();
    }

    /**
     * @param array<string, Concrete[]> $values
     */
    private function createObject(string $className, string $key, array $values = []): Concrete
    {
        $fullClassName = '\\Pimcore\\Model\\DataObject\\' . $className;
        /** @var Concrete $object */
        $object = new $fullClassName();
        $object->setParentId(1);
        $object->setKey($key);
        $object->setPublished(true);
        foreach ($values as $field => $value) {
            $object->set($field, $value);
        }
        $object->save();

        return $object;
    }

    /**
     * @return int[]
     */
    private function ownerIds(Concrete $product): array
    {
        RuntimeCache::clear();
        $product = Concrete::getById($product->getId(), ['force' => true]);
        $this->assertInstanceOf(Concrete::class, $product);

        return array_map(static fn (Concrete $owner): int => (int) $owner->getId(), $product->get('owners'));
    }

    private function deleteClasses(): void
    {
        foreach ([self::PRODUCT, self::BRAND, self::SUPPLIER] as $name) {
            ClassDefinition::getByName($name)?->delete();
        }
    }
}
