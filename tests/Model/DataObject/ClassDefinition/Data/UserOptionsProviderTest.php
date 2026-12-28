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
use Pimcore\Model\DataObject\Data\BlockElement;
use Pimcore\Model\DataObject\Service;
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

    private const BLOCK_CLASS_NAME = 'UserOptionsProviderBlockFixture';

    private ?ClassDefinition $class = null;

    private ?ClassDefinition $localizedClass = null;

    /** @var User[] */
    private array $users = [];

    private ?Concrete $object = null;

    private ?Concrete $localizedObject = null;

    private ?ClassDefinition $blockClass = null;

    private ?Concrete $blockObject = null;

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
        $this->blockObject?->delete();
        $this->blockClass?->delete();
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

    /**
     * The class' OWN definition instance, which is what the object editor enriches: a user field is
     * narrowed to the users the object holds only where it is identifiable as the field the
     * object's getter answers for, and a copy of it is not ({@see UserField::narrowsLayoutOptions()}).
     */
    private function classField(): UserField
    {
        $field = ClassDefinition::getById($this->class->getId())->getFieldDefinition(self::FIELD);
        $this->assertInstanceOf(UserField::class, $field);

        return $field;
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
        $field = $this->classField()->enrichLayoutDefinition($this->object);

        $this->assertTrue($field->jsonSerialize()['dynamicOptions']);
    }

    public function testLayoutOptionsDoNotGrowWithTheNumberOfUsers(): void
    {
        $field = $this->classField()->enrichLayoutDefinition($this->object);
        $options = $field->jsonSerialize()['options'];
        $length = strlen(json_encode($field->jsonSerialize()));

        $this->assertCount(1, $options);
        $this->assertSame((string) $this->object->getAssignee(), (string) $options[0]['value']);
        $this->assertStringContainsString('(Ada Lovelace)', $options[0]['key']);

        for ($i = 0; $i < 10; $i++) {
            $this->createUser('extra' . $i);
        }

        $again = $this->classField()->enrichLayoutDefinition($this->object);
        $this->assertSame($options, $again->jsonSerialize()['options']);
        $this->assertSame($length, strlen(json_encode($again->jsonSerialize())));
    }

    public function testLayoutOptionsAreEmptyWhenTheObjectHoldsNoUser(): void
    {
        $this->object->setAssignee(null);

        $field = $this->classField()->enrichLayoutDefinition($this->object);

        $this->assertSame([], $field->jsonSerialize()['options']);
    }

    public function testANonIntegralStoredValueIsNotReadAsAUserId(): void
    {
        // is_numeric() also answers true for '1.5' and '1e2': casting one names a user the object
        // does not hold, and emits an option whose value no longer matches the field's own value
        $field = $this->classField();
        $context = $this->lookupContext();
        $context['purpose'] = 'layout';

        foreach (['1.5', '1e2', '2.0', '+1'] as $stored) {
            $this->object->setAssignee($stored);

            $this->assertNull(
                $field->getOptionsForHeldValues($context),
                sprintf('the stored value %s was read as a user id', $stored)
            );

            // the context addresses the holder, so the narrowed list would have been authoritative:
            // not answering is what leaves the full list in place
            $this->assertSame(
                $this->allBackendUserIds(),
                $this->optionValues($this->resolveProvider()->getOptions($context, $field)),
                sprintf('the layout was narrowed from the stored value %s', $stored)
            );
        }

        $this->object->setAssignee((string) $this->users[0]->getId());
        $this->assertSame(
            [(int) $this->users[0]->getId()],
            $this->optionValues($field->getOptionsForHeldValues($context) ?? [])
        );
    }

    public function testLookupOffersEveryUserOrderedByNameWithBothLabelForms(): void
    {
        $this->createUser('zz-plain');

        $field = $this->classField();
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
        $field = $this->classField();
        $before = $field->getOptions();

        $this->resolveProvider()->getOptions($this->lookupContext(), $field);

        $this->assertSame($before, $field->getOptions());
    }

    public function testTheFullListIsResolvedOncePerDefinitionAndReusedAfterThat(): void
    {
        // enrichment is not a once-per-request event: every unsuppressed field definition lookup
        // enriches, a localized getter reaches that path on every read and the layout narrowing
        // reaches it once per language, so a list resolved per call is one user listing per read
        $provider = $this->resolveProvider();
        $field = $this->classField();
        $context = $this->lookupContext();
        $context['purpose'] = 'fielddefinition';

        $first = $provider->getOptions($context, $field);
        $this->assertSame($this->allBackendUserIds(), $this->optionValues($first));

        $added = $this->createUser('after-the-first-enrichment');
        $again = $provider->getOptions($context, $field);

        $this->assertSame($first, $again, 'the user listing ran again for the same definition');
        $this->assertNotContains((int) $added->getId(), $this->optionValues($again));

        // and it is this definition's list, not a list for every user field: one that has not
        // resolved one yet still gets the users there are now
        $fresh = (new UserField())->setName(self::FIELD);
        $this->assertContains(
            (int) $added->getId(),
            $this->optionValues($provider->getOptions($context, $fresh))
        );
    }

    public function testANarrowedLayoutIsNotHandedBackAsTheFullList(): void
    {
        $provider = $this->resolveProvider();
        $field = $this->classField();
        $expected = $this->allBackendUserIds();
        $context = $this->lookupContext();
        $context['purpose'] = 'fielddefinition';

        $this->assertSame($expected, $this->optionValues($provider->getOptions($context, $field)));

        // the layout enrichment leaves the narrowed list on the definition's own options
        $field->enrichLayoutDefinition($this->object);
        $this->assertCount(1, $field->getOptions());

        // so a reused list read back off those options would name the users one object holds as
        // every backend user
        $this->assertSame($expected, $this->optionValues($provider->getOptions($context, $field)));
    }

    public function testOptionsNeedNoUserManagementPermission(): void
    {
        $this->setBackendUser($this->createUser('objects-only', '', '', ['objects']));

        $options = $this->resolveProvider()->getOptions($this->lookupContext(), $this->classField());

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
    }

    public function testProviderIsPublicInTheContainer(): void
    {
        $this->assertInstanceOf(UserOptionsProvider::class, $this->resolveProvider());
    }

    public function testClassDefinitionReadWithoutEnrichmentCarriesNoOptions(): void
    {
        $field = ClassDefinition::getById($this->class->getId())->getFieldDefinition(self::FIELD);

        // The option list is built at the enrichment boundary and kept out of the serialized
        // definition, so a read that enriches nothing carries none, and the field is not dynamic
        // until a provider has been asked something. getOptions() and the serialized form differ
        // here on purpose: the first reports "nobody resolved this", the second has no null to
        // give an editor and normalises it to an empty list.
        $this->assertNull($field->getOptions());
        $this->assertFalse($field->jsonSerialize()['dynamicOptions']);
        $this->assertSame([], $field->jsonSerialize()['options']);
    }

    public function testDefaultValueSurvivesLayoutEnrichment(): void
    {
        $field = $this->classField();
        $field->setDefaultValue('42');

        $field->enrichLayoutDefinition($this->object);

        $this->assertSame('42', $field->getDefaultValue());
    }

    public function testGridConfigOffersEveryUser(): void
    {
        $options = $this->resolveProvider()->getOptions(
            ['object' => null, 'fieldname' => self::FIELD, 'purpose' => 'gridconfig'],
            $this->classField()
        );

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
    }

    public function testAContainerTheContextCannotAddressKeepsEveryUser(): void
    {
        // narrowing it would answer with a user that container does not hold, and an empty list
        // leaves the stored id with no label - so it keeps the list it had before
        $context = $this->lookupContext();
        $context['purpose'] = 'layout';
        $context['containerType'] = 'fieldcollection';

        $field = $this->classField();

        $this->assertSame(
            $this->allBackendUserIds(),
            $this->optionValues($this->resolveProvider()->getOptions($context, $field))
        );
        $this->assertTrue($this->resolveProvider()->hasStaticOptions($context, $field));
    }

    public function testAFieldTheObjectHasNoGetterForKeepsEveryUser(): void
    {
        // the field collection layout service enriches with no container context at all
        $field = (new UserField())->setName('assigneeInsideAContainer');

        $options = $this->resolveProvider()->getOptions(
            ['object' => $this->object, 'purpose' => 'layout', 'fieldname' => 'assigneeInsideAContainer'],
            $field
        );

        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
    }

    public function testAContainerFieldOfTheSameNameIsNotAnsweredWithTheObjectsOwnField(): void
    {
        // a field collection declaring the class' own field name is enriched with the same context
        // the class' own field is, so a definition that is not the class' own narrows nothing
        $this->createUser('not-held-by-the-object');
        $field = (new UserField())->setName(self::FIELD);

        $options = $this->resolveProvider()->getOptions(
            ['object' => $this->object, 'purpose' => 'layout', 'fieldname' => self::FIELD],
            $field
        );

        $this->assertFalse($field->narrowsLayoutOptions(['object' => $this->object]));
        $this->assertSame($this->allBackendUserIds(), $this->optionValues($options));
        $this->assertNotSame(
            [(int) $this->object->getAssignee()],
            $this->optionValues($options),
            'the field collection field was answered with the object\'s own field'
        );
    }

    public function testANonConcreteObjectKeepsEveryUserInTheLayout(): void
    {
        $context = ['object' => null, 'purpose' => 'layout', 'fieldname' => self::FIELD];
        $field = $this->classField();

        $this->assertSame(
            $this->allBackendUserIds(),
            $this->optionValues($this->resolveProvider()->getOptions($context, $field))
        );

        // a definition build without an editor in front of it must not be told a list is waiting
        // for it: resolving one there is the listing this ticket is about
        $this->assertFalse($this->resolveProvider()->hasStaticOptions($context, $field));
    }

    public function testTheNarrowedLayoutIsTheOnlyListThatVariesWithTheObject(): void
    {
        $provider = $this->resolveProvider();
        $field = $this->classField();
        $layout = $this->lookupContext();
        $layout['purpose'] = 'layout';

        $this->assertFalse($provider->hasStaticOptions($layout, $field));
        $this->assertTrue($provider->hasStaticOptions($this->lookupContext(), $field));
        $this->assertTrue($provider->hasStaticOptions(
            ['object' => null, 'fieldname' => self::FIELD, 'purpose' => 'gridconfig'],
            $field
        ));
        $this->assertTrue($provider->hasStaticOptions(
            ['object' => null, 'fieldname' => self::FIELD, 'purpose' => 'fielddefinition'],
            $field
        ));
    }

    public function testTheGridCellKeepsTheBareUserId(): void
    {
        $field = $this->classField();
        $id = (string) $this->object->getAssignee();

        // Service::getStoreValueForObject() calls it with neither params nor a purpose, once per row
        $this->assertSame($id, $field->getDataForGrid($id, $this->object));
        $this->assertSame($id, $field->getDataForGrid($id, $this->object, ['purpose' => 'editmode']));
        $this->assertNull($field->getDataForGrid(null, $this->object));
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

    public function testLayoutOptionsOfAFieldInsideABlockAreTheUsersItsItemsHold(): void
    {
        $block = (new ClassDefinition\Data\Block())->setName('entries');
        $block->addChild((new UserField())->setName(self::FIELD));
        $root = (new ClassDefinition\Layout\Panel())->setName('root');
        $root->addChild($block);

        $class = new ClassDefinition();
        $class->setName(self::BLOCK_CLASS_NAME);
        $class->setLayoutDefinitions($root);
        $class->save();
        $this->blockClass = $class;

        $first = $this->createUser('block-first', 'Ada', 'Lovelace');
        $second = $this->createUser('block-second');
        $className = 'Pimcore\\Model\\DataObject\\' . self::BLOCK_CLASS_NAME;
        $object = new $className();
        $object->setParentId(1);
        $object->setKey('user-options-provider-block-' . uniqid());
        $object->setPublished(true);
        $object->setEntries([
            [self::FIELD => new BlockElement(self::FIELD, 'user', (string) $first->getId())],
            [self::FIELD => new BlockElement(self::FIELD, 'user', (string) $second->getId())],
            [self::FIELD => new BlockElement(self::FIELD, 'user', (string) $first->getId())],
        ]);
        $object->save();
        $this->blockObject = $object;

        $layout = ClassDefinition::getById($class->getId())->getLayoutDefinitions();
        Service::enrichLayoutDefinition($layout, $object);
        $field = $layout->getChildren()[0]->getFieldDefinition(self::FIELD, ['suppressEnrichment' => true]);
        $this->assertInstanceOf(UserField::class, $field);

        $serialized = $field->jsonSerialize();
        $this->assertTrue($serialized['dynamicOptions']);
        $expected = [(int) $first->getId(), (int) $second->getId()];
        sort($expected);
        $this->assertSame($expected, $this->optionValues($serialized['options']));

        $this->createUser('block-extra');
        $this->assertCount(2, $field->getOptionsForHeldValues([
            'object' => $object,
            'purpose' => 'layout',
            'fieldname' => self::FIELD,
            'subContainerType' => 'block',
            'subContainerKey' => 'entries',
        ]));
    }
}
