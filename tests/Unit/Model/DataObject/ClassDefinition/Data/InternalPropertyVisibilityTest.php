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
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\ClassDefinition\Service;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tool\Serialize;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;

/**
 * The `@internal` properties of the data types are the state of the definition, which is only to be changed
 * through the data type itself: they are `protected`, or `protected(set)` where they have to stay readable.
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
        $property = 'regex'; // protected

        try {
            $input->$property = '^[0-9]+$';
            $this->fail('Expected an Error');
        } catch (Error $error) {
            $this->assertStringContainsString('Cannot access protected property', $error->getMessage());
        }

        $select = new Select();
        $property = 'dynamicOptions'; // protected(set), stays readable

        $this->assertFalse($select->$property);

        try {
            $select->$property = true;
            $this->fail('Expected an Error');
        } catch (Error $error) {
            $this->assertStringContainsString('Cannot modify protected(set) property', $error->getMessage());
        }
    }

    public function testAnInternalPropertyCanNotBeUnsetFromTheOutside(): void
    {
        foreach (['regex' => new Input(), 'dynamicOptions' => new Select()] as $property => $definition) {
            try {
                unset($definition->$property);
                $this->fail('Expected an Error for ' . $property);
            } catch (Error) {
                $this->assertTrue($this->isInitialized($definition, $property));
            }
        }
    }

    public function testTheSettersChangeTheProperties(): void
    {
        $input = new Input();
        $input->setRegex('^[0-9]+$');
        $input->setColumnLength(20);
        $input->setUnique(true);

        $this->assertSame('^[0-9]+$', $input->getRegex());
        $this->assertSame(20, $input->getColumnLength());
        $this->assertTrue($input->getUnique());

        // what the definition is exported from
        $this->assertSame('^[0-9]+$', $input->jsonSerialize()['regex']);
        $this->assertSame(20, $input->jsonSerialize()['columnLength']);
        $this->assertTrue($input->jsonSerialize()['unique']);
    }

    public function testTheExportedStateIsTheSameAsWhenThePropertiesWerePublic(): void
    {
        $input = (new Input())->jsonSerialize();
        foreach (['name', 'fieldtype', 'defaultValue', 'columnLength', 'regex', 'regexFlags', 'unique', 'showCharCount', 'width'] as $key) {
            $this->assertArrayHasKey($key, $input);
        }

        // the internal state of a data type never belonged to it
        $localizedFields = (new Localizedfields())->jsonSerialize();
        foreach (['blockedVarsForExport', 'fieldDefinitionsCache', 'referencedFields'] as $key) {
            $this->assertArrayNotHasKey($key, $localizedFields);
        }
        $this->assertArrayHasKey('children', $localizedFields);
    }

    public function testTheDefinitionIsRestoredFromItsExportedState(): void
    {
        $input = new Input();
        $input->setName('code');
        $input->setRegex('^[0-9]+$');

        $restored = Input::__set_state(json_decode(json_encode($input), true));

        $this->assertSame('^[0-9]+$', $restored->getRegex());
        $this->assertSame('code', $restored->getName());
    }

    public function testBlockedVarsAreRemovedForTheExport(): void
    {
        $select = new Select();
        $select->setOptionsProviderClass('App\\Provider\\Options');
        $select->setOptions([['key' => 'a', 'value' => 'a']]);
        $this->assertTrue($this->isInitialized($select, 'options'));

        $layout = new Panel();
        $layout->setChildren([$select]);
        $definition = $layout;

        ClassDefinition::cleanupForExport($definition);

        $this->assertFalse($this->isInitialized($select, 'options'));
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

    public function testOnlyTheExportedPropertiesAreUnset(): void
    {
        $date = new Date();
        $this->assertTrue($this->isInitialized($date, 'columnType'));

        Service::unsetProperties($date, ['columnType', 'doesNotExist']);

        $this->assertFalse($this->isInitialized($date, 'columnType'));
        $this->assertTrue($this->isInitialized($date, 'name'));

        // the internal state of a data type is not part of the export and stays as it is
        $localizedFields = new Localizedfields();
        Service::unsetProperties($localizedFields, ['fieldDefinitionsCache', 'blockedVarsForExport', 'referencedFields']);

        foreach (['fieldDefinitionsCache', 'blockedVarsForExport', 'referencedFields'] as $property) {
            $this->assertTrue($this->isInitialized($localizedFields, $property), $property);
        }
    }

    public function testTheExportedPropertiesRestoreAnEqualDefinition(): void
    {
        $input = new Input();
        $input->setName('title');
        $input->setRegex('^[0-9]+$');
        $input->setColumnLength(20);
        $input->setUnique(true);

        $properties = Service::getExportedProperties($input);
        $this->assertSame('^[0-9]+$', $properties['regex']); // protected
        $this->assertSame(20, $properties['columnLength']); // protected
        $this->assertSame('title', $properties['name']); // public

        // an array cast prefixes the keys of the protected properties, so nothing would be restored from it
        $restored = Input::__set_state($properties);
        $this->assertSame('^[0-9]+$', $restored->getRegex());
        $this->assertSame(20, $restored->getColumnLength());
        $this->assertTrue($restored->getUnique());
        $this->assertSame($input->jsonSerialize(), $restored->jsonSerialize());

        // the internal state of a data type is not part of it
        $this->assertArrayNotHasKey('referencedFields', Service::getExportedProperties(new Localizedfields()));
        $this->assertArrayNotHasKey('blockedVarsForExport', $properties);
    }

    public function testRenewingTheReferencesLeavesADefinitionAlone(): void
    {
        $input = new Input();
        $input->setRegex('^[0-9]+$');
        $select = new Select();

        $this->assertSame($input, ElementService::renewReferences($input));
        $this->assertSame('^[0-9]+$', $input->getRegex());
        $this->assertSame([$select], ElementService::renewReferences([$select]));
    }

    public function testTheReferenceLoopsOfADefinitionCanBeRemoved(): void
    {
        $input = new Input();
        $input->setName('title');
        $input->setRegex('^[0-9]+$');

        $filtered = Serialize::removeReferenceLoops($input);

        $this->assertInstanceOf(Input::class, $filtered);
        $this->assertNotSame($input, $filtered);
        $this->assertSame('title', $filtered->getName());
        $this->assertSame('^[0-9]+$', $filtered->getRegex());
    }

    private function isInitialized(object $object, string $property): bool
    {
        return (new ReflectionProperty($object, $property))->isInitialized($object);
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
