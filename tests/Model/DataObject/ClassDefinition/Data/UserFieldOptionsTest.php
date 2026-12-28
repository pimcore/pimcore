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
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\User as UserField;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\User;
use Pimcore\Tests\Support\Helper\Pimcore as PimcoreModule;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use Pimcore\Tool\Authentication;
use Pimcore\Tool\Serialize;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

/**
 * The option list of a user field is resolved once, at the enrichment boundary, with one bounded
 * query - not while a definition loads, unserializes or is saved against.
 */
class UserFieldOptionsTest extends ModelTestCase
{
    private const USERNAME_PREFIX = 'userfieldoptions_';

    private const CLASS_NAME = 'UserFieldOptionsTest';

    private const CLASS_ID = 'ufot';

    private const FIELD_NAME = 'owner';

    private const USER_TABLES_PATTERN = '/\b(users|users_workspaces_\w+)\b/i';

    private const SMALL_POPULATION = 2;

    private const LARGE_POPULATION = 20;

    private DebugDataHolder $debugDataHolder;

    private ClassDefinition $class;

    /**
     * @var User[]
     */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        TestHelper::cleanUp();

        $container = $this->getModule('\\' . PimcoreModule::class)->_getContainer();
        if (!$container->has('doctrine.debug_data_holder')) {
            $this->markTestSkipped('The Doctrine debug data holder is only registered when the kernel runs in debug mode.');
        }

        $this->debugDataHolder = $container->get('doctrine.debug_data_holder');

        $field = new UserField();
        $field->setName(self::FIELD_NAME);
        $field->setTitle('Owner');
        $panel = new ClassDefinition\Layout\Panel();
        $panel->setName('pimcore_root');
        $panel->addChild($field);

        $this->class = new ClassDefinition();
        $this->class->setName(self::CLASS_NAME);
        $this->class->setId(self::CLASS_ID);
        $this->class->setLayoutDefinitions($panel);
        $this->class->save();
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $user) {
            $user->delete();
        }
        $this->users = [];
        $this->class->delete();
        Pimcore::unsetAdminMode();

        parent::tearDown();
    }

    public function testOptionBuildStatementCountDoesNotGrowWithUserCount(): void
    {
        $this->populateUsers(self::SMALL_POPULATION);
        $small = $this->countStatementsOf(fn () => (new UserField())->configureOptions());

        $this->populateUsers(self::LARGE_POPULATION - self::SMALL_POPULATION);
        $large = $this->countStatementsOf(fn () => (new UserField())->configureOptions());

        $this->assertGreaterThan(0, $small, 'The counter saw no statement, so it is not live.');
        $this->assertSame($small, $large);
    }

    public function testConfigureOptionsMatchesPerUserHydration(): void
    {
        foreach ([self::SMALL_POPULATION, self::LARGE_POPULATION - self::SMALL_POPULATION] as $add) {
            $this->populateUsers($add);

            $field = new UserField();
            $field->configureOptions();

            $this->assertSame($this->expectedOptions(), $field->getOptions());
        }
    }

    public function testClassLoadIssuesNoUserStatementsInEitherMode(): void
    {
        $this->populateUsers(self::SMALL_POPULATION);

        foreach ([true, false] as $admin) {
            $admin ? Pimcore::setAdminMode() : Pimcore::unsetAdminMode();

            $class = null;
            $statements = $this->userStatementsOf(function () use (&$class) {
                $class = ClassDefinition::getById(self::CLASS_ID, true);
            });

            $this->assertSame([], $statements);
            $this->assertEmpty($class->getFieldDefinition(self::FIELD_NAME, ['suppressEnrichment' => true])->getOptions());
        }
    }

    public function testSaveIssuesAtMostOneUserLookupIndependentOfPopulation(): void
    {
        $existing = $this->createUser('owner');
        $counts = [];
        $lookups = [];
        // Version::setUserId() looks up user 0 on the first save of a process, which is not the field's doing
        User::getById(0);
        foreach ([self::SMALL_POPULATION, self::LARGE_POPULATION - self::SMALL_POPULATION] as $add) {
            $this->populateUsers($add);

            foreach ([$existing->getId(), null] as $value) {
                $object = $this->newObject($value);
                // a freshly loaded definition has no options yet, which is the state a save finds after a request starts
                ClassDefinition::getById(self::CLASS_ID, true);
                RuntimeCache::getInstance()->offsetUnset('user_' . $existing->getId());
                $statements = $this->userStatementsOf(fn () => $object->save());
                $counts[$value === null ? 'empty' : 'set'][] = count($statements);
                $lookups[] = count(preg_grep('/FROM\s+`?users`?\b/i', $statements));
                $object->delete();
            }
        }

        $this->assertSame($counts['set'][0], $counts['set'][1]);
        $this->assertLessThanOrEqual(1, max($lookups));
        $this->assertSame([0, 0], $counts['empty']);
    }

    public function testCheckValidityWorksWithEmptyOptions(): void
    {
        $user = $this->createUser('valid');
        $field = new UserField();
        $field->setName(self::FIELD_NAME);

        $this->assertEmpty($field->getOptions());
        $field->checkValidity($user->getId());

        $this->expectException(StructuredValidationException::class);
        $field->checkValidity((int) Pimcore\Db::get()->fetchOne('SELECT MAX(id) FROM users') + 1000);
    }

    public function testUnserializingCustomLayoutIssuesNoUserStatements(): void
    {
        $this->populateUsers(self::SMALL_POPULATION);
        $panel = new ClassDefinition\Layout\Panel();
        $panel->addChild(new UserField());
        $serialized = Serialize::serialize($panel);

        $statements = $this->userStatementsOf(fn () => Serialize::unserialize($serialized));

        $this->assertSame([], $statements);
    }

    public function testEnrichmentBoundaryResolvesOptions(): void
    {
        $this->populateUsers(self::SMALL_POPULATION);
        $expected = $this->expectedOptions();

        Pimcore::setAdminMode();
        $class = ClassDefinition::getById(self::CLASS_ID, true);
        $field = $class->getFieldDefinition(self::FIELD_NAME);
        $this->assertSame($expected, $field->getOptions());
        $this->assertFalse($field->jsonSerialize()['dynamicOptions']);

        // The layout is the other enrichment boundary, and it resolves against the object that
        // holds the field: the users that object holds, not one per backend user. What this test
        // owns is that the list is BUILT at the boundary instead of carried in from the load -
        // UserOptionsProviderTest owns how wide it is, and how it narrows.
        $owner = $this->users[0];
        $layout = $class->getLayoutDefinitions();
        DataObject\Service::enrichLayoutDefinition($layout, $this->newObject($owner->getId()));
        $node = $layout->getChildren()[0];
        $this->assertInstanceOf(UserField::class, $node);
        $this->assertSame([$this->optionFor($owner)], $node->getOptions());
        $this->assertTrue($node->jsonSerialize()['dynamicOptions']);
    }

    /**
     * Enrichment runs on every read of a field definition in the admin context, not once per definition
     * load - getFieldDefinitions() enriches definitions the runtime cache already holds, and
     * Concrete\Dao::getData() calls it for every object it loads. So N reads of one definition must still
     * cost one option query, through either enrichment method.
     */
    public function testRepeatedAdminReadsBuildTheOptionListOnce(): void
    {
        $this->populateUsers(self::SMALL_POPULATION);
        $expected = $this->expectedOptions();

        Pimcore::setAdminMode();
        // the state a request starts in: a definition nobody has enriched
        $class = ClassDefinition::getById(self::CLASS_ID, true);

        $first = $this->userStatementsOf(function () use ($class, $expected): void {
            $this->assertSame($expected, $class->getFieldDefinition(self::FIELD_NAME)->getOptions());
        });

        $again = $this->userStatementsOf(function () use ($class, $expected): void {
            for ($i = 0; $i < 10; $i++) {
                $this->assertSame($expected, $class->getFieldDefinitions()[self::FIELD_NAME]->getOptions());
                $this->assertSame($expected, $class->getFieldDefinition(self::FIELD_NAME)->getOptions());
                $this->assertSame($expected, $class->getFieldDefinition(self::FIELD_NAME)->enrichLayoutDefinition(null)->getOptions());
            }
        });

        $this->assertCount(1, $first, 'the option list is built with one bounded query');
        $this->assertSame([], $again, 'a resolved option list is not rebuilt by a further enrichment');
    }

    /**
     * The explicit read boundary - what DataObject\Service::getOptionsForSelectField() and, through it,
     * the pimcore_data_object_select_options() Twig function answer - resolves the list itself, because
     * enrichment is suppressed everywhere outside the admin context.
     */
    public function testExplicitOptionReadResolvesOptionsOutsideAdminMode(): void
    {
        $this->populateUsers(self::SMALL_POPULATION);

        $expected = [];
        foreach ($this->expectedOptions() as $option) {
            $expected[$option['value']] = $option['key'];
        }

        Pimcore::unsetAdminMode();
        // the state a frontend request finds: a definition nobody has enriched
        ClassDefinition::getById(self::CLASS_ID, true);
        $object = $this->newObject(null);

        $options = null;
        $first = $this->userStatementsOf(function () use ($object, &$options): void {
            $options = DataObject\Service::getOptionsForSelectField($object, self::FIELD_NAME);
        });
        $again = $this->userStatementsOf(function () use ($object): void {
            DataObject\Service::getOptionsForSelectField($object, self::FIELD_NAME);
        });

        $this->assertSame($expected, $options);
        $this->assertCount(1, $first, 'the option list is built with one bounded query');
        $this->assertSame([], $again, 'a resolved list is not rebuilt on the next read');
    }

    private function populateUsers(int $count): void
    {
        $start = count($this->users);
        for ($i = 0; $i < $count; $i++) {
            $this->createUser('u' . ($start + $i));
        }
    }

    private function createUser(string $suffix): User
    {
        $username = self::USERNAME_PREFIX . $suffix;
        $user = User::create([
            'parentId' => 0,
            'username' => $username,
            'password' => Authentication::getPasswordHash($username, $username),
            'active' => true,
            'firstname' => $suffix === 'u0' ? 'First' : '',
            'lastname' => $suffix === 'u0' ? 'Last' : '',
        ]);
        $this->users[] = $user;

        return $user;
    }

    /**
     * @return array<int, array{value: int, key: string}>
     */
    private function expectedOptions(): array
    {
        $list = new User\Listing();
        $list->setOrder('asc');
        $list->setOrderKey('name');

        $options = [];
        foreach ($list->load() as $user) {
            $options[] = $this->optionFor($user);
        }

        return $options;
    }

    /**
     * @return array{value: int, key: string}
     */
    private function optionFor(User $user): array
    {
        $key = $user->getName();
        if (!empty($user->getFirstname()) || !empty($user->getLastname())) {
            $key .= ' (' . $user->getFirstname() . ' ' . $user->getLastname() . ')';
        }

        return ['value' => $user->getId(), 'key' => $key];
    }

    private function newObject(?int $owner): DataObject\Concrete
    {
        $class = '\\Pimcore\\Model\\DataObject\\' . self::CLASS_NAME;
        $object = new $class();
        $object->setParent(DataObject::getByPath('/'));
        $object->setKey(uniqid('ufo'));
        $object->setPublished(true);
        $object->setOwner($owner === null ? null : (string) $owner);

        return $object;
    }

    /**
     * @return string[]
     */
    private function userStatementsOf(callable $action): array
    {
        $this->debugDataHolder->reset();
        $action();

        $statements = [];
        foreach ($this->debugDataHolder->getData() as $queries) {
            foreach ($queries as $query) {
                if (preg_match(self::USER_TABLES_PATTERN, $query['sql'])) {
                    $statements[] = $query['sql'];
                }
            }
        }

        return $statements;
    }

    private function countStatementsOf(callable $action): int
    {
        $this->debugDataHolder->reset();
        $action();

        $count = 0;
        foreach ($this->debugDataHolder->getData() as $queries) {
            $count += count($queries);
        }

        return $count;
    }
}
