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

namespace Pimcore\Tests\Model\DataObject\ClassDefinition\Data;

use Pimcore;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\User as UserField;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\SelectOptionsProviderInterface;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\UserOptionsProvider;
use Pimcore\Model\DataObject\ClassDefinition\Helper\OptionsProviderResolver;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tool;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class UserOptionsProviderTest extends ModelTestCase
{
    private const CLASS_NAME = 'UserOptionsProviderFixture';

    private const LOCALIZED_CLASS_NAME = 'UserOptionsProviderLocalizedFixture';

    private const FIELD = 'assignee';

    private ?ClassDefinition $class = null;

    private ?ClassDefinition $localizedClass = null;

    /** @var User[] */
    private array $users = [];

    private ?Concrete $object = null;

    private ?Concrete $localizedObject = null;

    protected function needsDb(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $field = (new UserField())->setName(self::FIELD);
        $root = (new ClassDefinition\Layout\Panel())->setName('root');
        $root->addChild($field);

        $class = new ClassDefinition();
        $class->setName(self::CLASS_NAME);
        $class->setLayoutDefinitions($root);
        $class->save();
        $this->class = $class;

        $holder = $this->createUser('holder', 'Ada', 'Lovelace');
        $className = 'Pimcore\\Model\\DataObject\\' . self::CLASS_NAME;
        $object = new $className();
        $object->setParentId(1);
        $object->setKey('user-options-provider-' . uniqid());
        $object->setPublished(true);
        $object->setAssignee((string) $holder->getId());
        $object->save();
        $this->object = $object;
    }

    protected function tearDown(): void
    {
        $this->localizedObject?->delete();
        $this->object?->delete();
        foreach ($this->users as $user) {
            $user->delete();
        }
        $this->localizedClass?->delete();
        $this->class?->delete();
        $this->setBackendUser(null);

        parent::tearDown();
    }

    private function createUser(string $name, string $first = '', string $last = '', array $permissions = []): User
    {
        $user = new User();
        $user->setParentId(0);
        $user->setName($name . '-' . uniqid());
        $user->setFirstname($first);
        $user->setLastname($last);
        $user->setActive(true);
        $user->setAdmin(false);
        $user->setPermissions($permissions);
        $user->save();
        $this->users[] = $user;

        return $user;
    }

    private function freshField(): UserField
    {
        $field = ClassDefinition::getById($this->class->getId())->getFieldDefinition(self::FIELD);
        $this->assertInstanceOf(UserField::class, $field);

        return clone $field;
    }

    private function lookupContext(): array
    {
        return ['object' => $this->object, 'fieldname' => self::FIELD, 'class' => $this->object->getClass()];
    }

    private function allBackendUserIds(): array
    {
        $ids = array_map(static fn (User $user) => (int) $user->getId(), (new User\Listing())->load());
        sort($ids);

        return $ids;
    }

    private function optionValues(array $options): array
    {
        $values = array_map(static fn (array $option) => (int) $option['value'], $options);
        sort($values);

        return $values;
    }

    private function resolveProvider(): SelectOptionsProviderInterface
    {
        $provider = OptionsProviderResolver::resolveProvider(
            (new UserField())->getOptionsProviderClass(),
            OptionsProviderResolver::MODE_SELECT
        );
        $this->assertInstanceOf(SelectOptionsProviderInterface::class, $provider);

        return $provider;
    }

    private function setBackendUser(?User $user): void
    {
        $resolver = Pimcore::getContainer()->get(TokenStorageUserResolver::class);
        $storage = (new ReflectionProperty(TokenStorageUserResolver::class, 'tokenStorage'))->getValue($resolver);
        $storage->setToken($user === null ? null : new UsernamePasswordToken(new SecurityUser($user), 'pimcore_admin'));
    }

    public function testLayoutEnrichmentReportsDynamicOptions(): void
    {
        $field = $this->freshField()->enrichLayoutDefinition($this->object);

        $this->assertTrue($field->jsonSerialize()['dynamicOptions']);
    }

    public function testLayoutOptionsDoNotGrowWithTheNumberOfUsers(): void
    {
        $field = $this->freshField()->enrichLayoutDefinition($this->object);
        $options = $field->jsonSerialize()['options'];
        $length = strlen(json_encode($field->jsonSerialize()));

        $this->assertCount(1, $options);
        $this->assertSame((string) $this->object->getAssignee(), (string) $options[0]['value']);
        $this->assertStringContainsString('(Ada Lovelace)', $options[0]['key']);

        for ($i = 0; $i < 10; $i++) {
            $this->createUser('extra' . $i);
        }

        $again = $this->freshField()->enrichLayoutDefinition($this->object);
        $this->assertSame($options, $again->jsonSerialize()['options']);
        $this->assertSame($length, strlen(json_encode($again->jsonSerialize())));
    }

    public function testLayoutOptionsAreEmptyWhenTheObjectHoldsNoUser(): void
    {
        $this->object->setAssignee(null);

        $field = $this->freshField()->enrichLayoutDefinition($this->object);

        $this->assertSame([], $field->jsonSerialize()['options']);
    }

    public function testLookupOffersEveryUserOrderedByNameWithBothLabelForms(): void
    {
        $this->createUser('zz-plain');

        $field = $this->freshField();
        $options = $this->resolveProvider()->getOptions($this->lookupContext(), $field);

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));

        $names = array_map(static fn (array $option) => $option['key'], $options);
        $sorted = $names;
        sort($sorted, SORT_STRING | SORT_FLAG_CASE);
        $this->assertSame($sorted, $names);

        $labels = array_column($options, 'key', 'value');
        $this->assertMatchesRegularExpression('/^holder-\w+ \(Ada Lovelace\)$/', $labels[$this->object->getAssignee()]);
        $this->assertMatchesRegularExpression('/^zz-plain-\w+$/', end($names));
    }

    public function testLookupDoesNotLeaveTheListOnTheDefinition(): void
    {
        $field = $this->freshField();
        $before = $field->getOptions();

        $this->resolveProvider()->getOptions($this->lookupContext(), $field);

        $this->assertSame($before, $field->getOptions());
    }

    public function testOptionsNeedNoUserManagementPermission(): void
    {
        $this->setBackendUser($this->createUser('objects-only', '', '', ['objects']));

        $options = $this->resolveProvider()->getOptions($this->lookupContext(), $this->freshField());

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
    }

    public function testProviderIsPublicInTheContainer(): void
    {
        $this->assertInstanceOf(UserOptionsProvider::class, $this->resolveProvider());
    }

    public function testClassDefinitionReadWithoutEnrichmentIsUnchanged(): void
    {
        $field = ClassDefinition::getById($this->class->getId())->getFieldDefinition(self::FIELD);

        $this->assertFalse($field->jsonSerialize()['dynamicOptions']);
    }

    public function testDefaultValueSurvivesLayoutEnrichment(): void
    {
        $field = $this->freshField();
        $field->setDefaultValue('42');

        $field->enrichLayoutDefinition($this->object);

        $this->assertSame('42', $field->getDefaultValue());
    }

    public function testGridConfigOffersEveryUser(): void
    {
        $options = $this->resolveProvider()->getOptions(
            ['object' => null, 'fieldname' => self::FIELD, 'purpose' => 'gridconfig'],
            $this->freshField()
        );

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
    }

    public function testTheGridValueIsStillTheStoredId(): void
    {
        $value = $this->freshField()->getDataForGrid($this->object->getAssignee(), $this->object);

        $this->assertSame($this->object->getAssignee(), $value);
    }

    public function testAContainerTheContextCannotAddressFallsBackToTheFullList(): void
    {
        $context = $this->lookupContext();
        $context['purpose'] = 'layout';
        $context['containerType'] = 'fieldcollection';

        $options = $this->resolveProvider()->getOptions($context, $this->freshField());

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
    }

    public function testAFieldTheObjectHasNoGetterForFallsBackToTheFullList(): void
    {
        // the field collection layout service enriches with no container context at all, so a field
        // defined inside the collection is resolved against the object and finds no getter there
        $field = (new UserField())->setName('assigneeInsideAContainer');

        $options = $this->resolveProvider()->getOptions(
            ['object' => $this->object, 'purpose' => 'layout', 'fieldname' => 'assigneeInsideAContainer'],
            $field
        );

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
    }

    public function testLayoutOptionsCoverEveryLanguageOfALocalizedField(): void
    {
        $languages = Tool::getValidLanguages();
        if (count($languages) < 2) {
            $this->markTestSkipped('needs at least two valid languages');
        }

        $field = (new UserField())->setName(self::FIELD);
        $localizedfields = (new ClassDefinition\Data\Localizedfields())->setName('localizedfields');
        $localizedfields->addChild($field);
        $root = (new ClassDefinition\Layout\Panel())->setName('root');
        $root->addChild($localizedfields);

        $class = new ClassDefinition();
        $class->setName(self::LOCALIZED_CLASS_NAME);
        $class->setLayoutDefinitions($root);
        $class->save();
        $this->localizedClass = $class;

        $first = $this->createUser('first-language', 'Ada', 'Lovelace');
        $second = $this->createUser('second-language', 'Grace', 'Hopper');

        $className = 'Pimcore\\Model\\DataObject\\' . self::LOCALIZED_CLASS_NAME;
        $object = new $className();
        $object->setParentId(1);
        $object->setKey('user-options-provider-localized-' . uniqid());
        $object->setPublished(true);
        $object->setAssignee((string) $first->getId(), $languages[0]);
        $object->setAssignee((string) $second->getId(), $languages[1]);
        $object->save();
        $this->localizedObject = $object;

        $definition = ClassDefinition::getById($class->getId())
            ->getFieldDefinition('localizedfields')
            ->getFieldDefinition(self::FIELD);
        $this->assertInstanceOf(UserField::class, $definition);

        $options = $definition->getOptionsForHeldValues([
            'object' => $object,
            'purpose' => 'layout',
            'fieldname' => self::FIELD,
            'ownerType' => 'localizedfield',
            'ownerName' => 'localizedfields',
        ]);
        $this->assertIsArray($options);

        $expected = [(int) $first->getId(), (int) $second->getId()];
        sort($expected);
        $this->assertSame($expected, $this->optionValues($options));
    }
}
