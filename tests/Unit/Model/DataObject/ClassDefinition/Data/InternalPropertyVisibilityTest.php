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

use Error;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Date;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\ClassDefinition\Service;
use Pimcore\Tests\Support\Test\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * The `@internal` properties of the data types are the state of the definition, which is only to be changed
 * through the data type itself: they stay readable, but their set visibility is `protected`.
 */
class InternalPropertyVisibilityTest extends TestCase
{
    public function testInternalPropertiesCanOnlyBeSetByTheDataTypeItself(): void
    {
        $writable = [];
        foreach ($this->getDataTypeClasses() as $class) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }

                if (!str_contains((string) $property->getDocComment(), '@internal') || !$property->isPublic()) {
                    continue;
                }

                // the properties of the layout components are not part of the data types, even if they share a trait
                if ($this->isDeclaredByALayoutTrait($class, $property->getName())) {
                    continue;
                }

                // a redeclared property can not be more restrictive than the one of the parent
                $parentProperty = $class->getParentClass() && $class->getParentClass()->hasProperty($property->getName())
                    ? $class->getParentClass()->getProperty($property->getName())
                    : null;
                if ($parentProperty && !$parentProperty->isProtectedSet() && !$parentProperty->isPrivateSet()) {
                    continue;
                }

                if (!$property->isProtectedSet() && !$property->isPrivateSet() && !$property->isReadOnly()) {
                    $writable[] = $class->getShortName() . '::$' . $property->getName();
                }
            }
        }

        $this->assertSame([], $writable, 'Internal properties that can be written from the outside: ' . implode(', ', $writable));
    }

    public function testAnInternalPropertyCanNotBeWrittenFromTheOutside(): void
    {
        $input = new Input();
        $property = 'regex';

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Cannot modify protected(set) property');

        $input->$property = '^[0-9]+$';
    }

    public function testAnInternalPropertyCanNotBeUnsetFromTheOutside(): void
    {
        $input = new Input();
        $property = 'regex';

        $this->expectException(Error::class);

        unset($input->$property);
    }

    public function testTheSettersChangeTheReadableProperties(): void
    {
        $input = new Input();
        $input->setRegex('^[0-9]+$');
        $input->setColumnLength(20);
        $input->setUnique(true);

        $this->assertSame('^[0-9]+$', $input->regex);
        $this->assertSame(20, $input->columnLength);
        $this->assertTrue($input->unique);

        // what the definition is exported from
        $this->assertSame('^[0-9]+$', $input->jsonSerialize()['regex']);
        $this->assertSame(20, $input->jsonSerialize()['columnLength']);
    }

    public function testTheDefinitionIsRestoredFromItsExportedState(): void
    {
        $input = new Input();
        $input->setName('code');
        $input->setRegex('^[0-9]+$');

        $restored = Input::__set_state(json_decode(json_encode($input), true));

        $this->assertSame('^[0-9]+$', $restored->regex);
        $this->assertSame('code', $restored->getName());
    }

    public function testBlockedVarsAreRemovedForTheExport(): void
    {
        $select = new Select();
        $select->setOptionsProviderClass('App\\Provider\\Options');
        $select->setOptions([['key' => 'a', 'value' => 'a']]);
        $this->assertArrayHasKey('options', get_object_vars($select));

        $layout = new Panel();
        $layout->setChildren([$select]);
        $definition = $layout;

        ClassDefinition::cleanupForExport($definition);

        $this->assertArrayNotHasKey('options', get_object_vars($select));
        $this->assertSame('App\\Provider\\Options', $select->getOptionsProviderClass());
    }

    public function testDynamicOptionsAreRemovedFromTheGeneratedDefinition(): void
    {
        $select = new Select();
        $select->setName('choice');
        $select->setOptionsProviderClass('App\\Provider\\Options');
        $select->setOptions([['key' => 'a', 'value' => 'a']]);

        $layout = new Panel();
        $layout->setChildren([$select]);

        $class = new ClassDefinition();
        $class->setName('InternalPropertyVisibility');
        $class->setLayoutDefinitions($layout);

        $json = json_decode(Service::generateClassDefinitionJson($class), true);

        $exported = $json['layoutDefinitions']['children'][0];
        $this->assertSame('choice', $exported['name']);
        $this->assertSame('App\\Provider\\Options', $exported['optionsProviderClass']);
        $this->assertSame([], $exported['options']);
    }

    public function testOnlyTheAccessibleBlockedVarsAreUnset(): void
    {
        $date = new Date();
        $this->assertArrayHasKey('columnType', get_object_vars($date));

        Service::unsetProperties($date, ['columnType', 'doesNotExist']);

        $this->assertArrayNotHasKey('columnType', get_object_vars($date));
        $this->assertArrayHasKey('name', get_object_vars($date));
    }

    private function isDeclaredByALayoutTrait(ReflectionClass $class, string $propertyName): bool
    {
        foreach ($class->getTraits() as $trait) {
            if (str_starts_with($trait->getName(), 'Pimcore\\Model\\DataObject\\ClassDefinition\\Layout\\') && $trait->hasProperty($propertyName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ReflectionClass<object>[]
     */
    private function getDataTypeClasses(): array
    {
        $directory = (new ReflectionClass(Input::class))->getFileName();
        $directory = dirname($directory);

        $classes = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!str_ends_with((string) $file, '.php')) {
                continue;
            }

            $relativePath = substr((string) $file, strlen($directory) + 1, -4);
            $className = 'Pimcore\\Model\\DataObject\\ClassDefinition\\Data\\' . str_replace('/', '\\', $relativePath);
            if (class_exists($className)) {
                $classes[] = new ReflectionClass($className);
            }
        }

        $this->assertGreaterThan(50, count($classes));

        return $classes;
    }
}
