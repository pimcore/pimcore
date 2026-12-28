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

use Doctrine\DBAL\Exception\TableNotFoundException;
use Pimcore;
use Pimcore\Db;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\Label\Dao as LabelDao;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\LabelResolver;
use Pimcore\Model\DataObject\Classificationstore\LabelResolverInterface;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tests\Support\Helper\Pimcore as PimcoreModule;
use Pimcore\Tests\Support\Model\ShippedLabelContractResolver;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tool;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Contracts\Service\ResetInterface;
use function array_map;
use function is_subclass_of;
use function method_exists;
use function sort;

/**
 * The title and description chains. The test environment configures `de` to fall back to `en` and
 * `de_AT` to fall back to `de`, leaves `fr` without a fallback, and resolves the default language
 * to `en` (tests/Support/Resources/system_settings.json).
 *
 * @group model.classificationstore.label
 */
final class LabelResolverTest extends ModelTestCase
{
    use LabelFixtureTrait;

    private const TABLE_HIDDEN = 'cs_labels_unreadable';

    private const LANGUAGE_DE = 'de';

    private const LANGUAGE_DE_AT = 'de_AT';

    private const LANGUAGE_EN = 'en';

    private const LANGUAGE_FR = 'fr';

    private const TITLE_DE = 'Höhe';

    private const OWN_TITLE = 'Key title';

    private const DESCRIPTION_ACCESSOR = 'getDescription';

    /**
     * @var list<string> sorted, as methodNamesOf() returns them
     */
    private const SHIPPED_CONTRACT_METHODS = ['getStoredTitle', 'getTitle', 'preload'];

    /**
     * @var list<string> the shipped three plus the two provenance lookups, inherited ones included
     */
    private const PROVENANCE_CONTRACT_METHODS = [
        'getStoredTitle',
        'getTitle',
        'preload',
        'resolveDescription',
        'resolveTitle',
    ];

    private const OWN_DESCRIPTION = 'Own description';

    private const TITLE_UPDATED = 'Bauhöhe';

    private const TITLE_EN = 'Height';

    private const DESCRIPTION_DE = 'Die Höhe des Artikels';

    private const DESCRIPTION_EN = 'The height of the article';

    /**
     * Store, collection, group and sub-group have no title column, so their title chain has no
     * title rung.
     */
    private const TITLELESS_TYPES = [
        LabelEntityType::Store,
        LabelEntityType::Collection,
        LabelEntityType::Group,
        LabelEntityType::SubGroup,
    ];

    private const ALL_TYPES = [
        LabelEntityType::Store,
        LabelEntityType::Collection,
        LabelEntityType::Group,
        LabelEntityType::SubGroup,
        LabelEntityType::Key,
    ];

    private SystemSettingsConfig $systemSettings;

    /**
     * @var array<string, mixed>
     */
    private array $originalSystemSettings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->systemSettings = $this->getModule('\\' . PimcoreModule::class)->grabService(SystemSettingsConfig::class);
        $this->originalSystemSettings = $this->systemSettings->get();
    }

    protected function tearDown(): void
    {
        $this->systemSettings->testSave($this->originalSystemSettings);
        $this->deleteLabelFixtures();

        parent::tearDown();
    }

    public function testAKeyTitleWalksTheRequestedLanguageFallbackOwnTitleAndName(): void
    {
        $key = $this->createEntity(LabelEntityType::Key);
        $this->assertInstanceOf(KeyConfig::class, $key);
        $key->setTitle(self::OWN_TITLE);
        $keyId = (int) $key->getId();

        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_DE, self::TITLE_DE, null);
        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_EN, self::TITLE_EN, null);
        $this->assertSame(self::TITLE_DE, $this->resolver()->getTitle($key, self::LANGUAGE_DE));

        $this->removeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_DE);
        $this->assertSame(self::TITLE_EN, $this->resolver()->getTitle($key, self::LANGUAGE_DE));

        $this->removeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_EN);
        $this->assertSame(self::OWN_TITLE, $this->resolver()->getTitle($key, self::LANGUAGE_DE));

        // the column is NOT NULL DEFAULT '' while the property is nullable, so both are empty
        $key->setTitle('');
        $this->assertSame($key->getName(), $this->resolver()->getTitle($key, self::LANGUAGE_DE));

        $key->setTitle(self::OWN_TITLE);
        $this->assertSame(self::OWN_TITLE, $this->resolver()->getTitle($key, self::LANGUAGE_DE));
    }

    /**
     * `de_AT` falls back to `de`, which falls back to `en`: a rung two steps away has to answer,
     * and a nearer one has to win over it.
     */
    public function testTheChainWalksTheConfiguredFallbacksTransitively(): void
    {
        $this->assertSame([self::LANGUAGE_DE], Tool::getFallbackLanguagesFor(self::LANGUAGE_DE_AT));
        $this->assertSame([self::LANGUAGE_EN], Tool::getFallbackLanguagesFor(self::LANGUAGE_DE));

        $group = $this->createEntity(LabelEntityType::Group);
        $groupId = (int) $group->getId();

        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_EN, self::TITLE_EN, self::DESCRIPTION_EN);
        $this->assertSame(self::TITLE_EN, $this->resolver()->getTitle($group, self::LANGUAGE_DE_AT));
        $this->assertSame(self::DESCRIPTION_EN, $this->resolver()->getDescription($group, self::LANGUAGE_DE_AT));

        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_DE, self::TITLE_DE, self::DESCRIPTION_DE);
        $this->assertSame(self::TITLE_DE, $this->resolver()->getTitle($group, self::LANGUAGE_DE_AT));
        $this->assertSame(self::DESCRIPTION_DE, $this->resolver()->getDescription($group, self::LANGUAGE_DE_AT));
    }

    /**
     * The ordinary installation: fallback_languages is empty until an operator fills it in, so the
     * default language is the only rung between the requested language and the technical name.
     */
    public function testTheChainEndsAtTheDefaultLanguageWhenNoFallbackIsConfigured(): void
    {
        $this->assertSame([], Tool::getFallbackLanguagesFor(self::LANGUAGE_FR));
        $this->assertSame(self::LANGUAGE_EN, Tool::getDefaultLanguage());

        $key = $this->createEntity(LabelEntityType::Key);
        $this->assertInstanceOf(KeyConfig::class, $key);
        $key->setTitle(self::OWN_TITLE);
        $keyId = (int) $key->getId();

        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_EN, self::TITLE_EN, self::DESCRIPTION_EN);
        $this->assertSame(self::TITLE_EN, $this->resolver()->getTitle($key, self::LANGUAGE_FR));
        $this->assertSame(self::DESCRIPTION_EN, $this->resolver()->getDescription($key, self::LANGUAGE_FR));

        $this->removeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_EN);
        $this->assertSame(
            self::OWN_TITLE,
            $this->resolver()->getTitle($key, self::LANGUAGE_FR),
            'the own title rung follows the default language, not the requested one'
        );
    }

    /**
     * Two languages configured as each other's fallback. The walk has to end at the second one
     * rather than loop between them.
     */
    public function testAFallbackCycleEndsAtTheLanguagesItContains(): void
    {
        $settings = $this->originalSystemSettings;
        $settings['general']['fallback_languages'][self::LANGUAGE_DE] = self::LANGUAGE_EN;
        $settings['general']['fallback_languages'][self::LANGUAGE_EN] = self::LANGUAGE_DE;
        $this->systemSettings->testSave($settings);

        $store = $this->createEntity(LabelEntityType::Store);
        $storeId = (int) $store->getId();

        $this->writeLabel(LabelEntityType::Store, $storeId, self::LANGUAGE_EN, self::TITLE_EN, self::DESCRIPTION_EN);
        $this->assertSame(self::TITLE_EN, $this->resolver()->getTitle($store, self::LANGUAGE_DE));
        $this->assertSame(self::DESCRIPTION_EN, $this->resolver()->getDescription($store, self::LANGUAGE_DE));

        $this->removeLabel(LabelEntityType::Store, $storeId, self::LANGUAGE_EN);
        $this->assertSame($store->getName(), $this->resolver()->getTitle($store, self::LANGUAGE_DE));
    }

    /**
     * The nullable twin of the title chain. An entity with no label row in any language of the
     * chain and nothing in its own title column has to answer null, where the title falls through
     * to the technical name - which the Studio layout paths must never publish.
     */
    public function testTheStoredTitleEndsAtNullWhereTheTitleEndsAtTheName(): void
    {
        foreach (self::ALL_TYPES as $entityType) {
            $entity = $this->createEntity($entityType);
            $because = self::because($entityType);

            $this->assertNull($this->resolver()->getStoredTitle($entity, self::LANGUAGE_DE), $because);
            $this->assertSame($entity->getName(), $this->resolver()->getTitle($entity, self::LANGUAGE_DE), $because);
        }
    }

    /**
     * One key through every rung of the chain: the two methods have to agree wherever a title is
     * stored, and part company only on the last rung, which only the title has.
     */
    public function testTheStoredTitleWalksTheSameChainAsTheTitle(): void
    {
        $key = $this->createEntity(LabelEntityType::Key);
        $this->assertInstanceOf(KeyConfig::class, $key);
        $key->setTitle(self::OWN_TITLE);
        $keyId = (int) $key->getId();

        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_DE, self::TITLE_DE, null);
        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_EN, self::TITLE_EN, null);
        $this->assertBothTitlesAre(self::TITLE_DE, $key);

        $this->removeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_DE);
        $this->assertBothTitlesAre(self::TITLE_EN, $key);

        $this->removeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_EN);
        $this->assertBothTitlesAre(self::OWN_TITLE, $key);

        // the column is NOT NULL DEFAULT '' while the property is nullable, so both are empty
        $key->setTitle('');
        $this->assertNull($this->resolver()->getStoredTitle($key, self::LANGUAGE_DE));
        $this->assertSame($key->getName(), $this->resolver()->getTitle($key, self::LANGUAGE_DE));
    }

    /**
     * A description already stops at null rather than at the name, so it needs no nullable twin -
     * the rung the twin exists to skip is the one the description chain does not have.
     *
     * @see self::testADescriptionNeverFallsThroughToTheName()
     */
    public function testADescriptionWithNothingStoredIsAlreadyNull(): void
    {
        $collection = $this->createEntity(LabelEntityType::Collection);
        $this->assertInstanceOf(CollectionConfig::class, $collection);

        $this->assertNull($this->resolver()->getDescription($collection, self::LANGUAGE_FR));
        $this->assertNull($this->resolver()->getStoredTitle($collection, self::LANGUAGE_FR));
    }

    /**
     * The contract studio-backend-bundle binds to. The implementation stays @internal, so a
     * consumer in another package has a BC promise only if the interface id is wired.
     */
    public function testTheInterfaceIdResolvesToTheResolver(): void
    {
        $container = Pimcore::getContainer();

        $this->assertTrue($container->has(LabelResolverInterface::class));
        $this->assertSame($this->resolver(), $container->get(LabelResolverInterface::class));
    }

    /**
     * The regression this pins: the contract a third party implements may not grow. A class written
     * against the three methods that shipped has to keep satisfying it, so every addition belongs on
     * {@see ResolvedLabelProviderInterface} instead.
     */
    public function testADoubleOfOnlyTheShippedMethodsStillSatisfiesTheContract(): void
    {
        $this->assertInstanceOf(LabelResolverInterface::class, new ShippedLabelContractResolver());
    }

    /**
     * The same promise stated as the method set, so that an addition fails here by name rather than
     * as an abstract-method error somewhere downstream.
     */
    public function testTheShippedContractDeclaresOnlyItsThreeMethods(): void
    {
        $this->assertSame(self::SHIPPED_CONTRACT_METHODS, self::methodNamesOf(LabelResolverInterface::class));
    }

    /**
     * The two provenance lookups live one level down, on an interface that extends the shipped one -
     * so a consumer injects a single contract and still reaches preload() and the plain titles.
     */
    public function testTheProvenanceContractExtendsTheShippedOneAndAddsTheTwoLookups(): void
    {
        $this->assertTrue(is_subclass_of(ResolvedLabelProviderInterface::class, LabelResolverInterface::class));
        $this->assertSame(
            self::PROVENANCE_CONTRACT_METHODS,
            self::methodNamesOf(ResolvedLabelProviderInterface::class)
        );
    }

    public function testTheProvenanceInterfaceIdResolvesToTheResolver(): void
    {
        $container = Pimcore::getContainer();

        $this->assertTrue($container->has(ResolvedLabelProviderInterface::class));
        $this->assertSame($this->resolver(), $container->get(ResolvedLabelProviderInterface::class));
    }

    /**
     * getDescription() is a method of the implementation, never of the contract: nothing reaches it
     * through an interface, and it was public on the class before the provenance lookups existed.
     */
    public function testTheDescriptionAccessorStaysOnTheImplementationOnly(): void
    {
        $this->assertTrue(method_exists(LabelResolver::class, self::DESCRIPTION_ACCESSOR));
        $this->assertTrue((new ReflectionMethod(LabelResolver::class, self::DESCRIPTION_ACCESSOR))->isPublic());
        $this->assertNotContains(self::DESCRIPTION_ACCESSOR, self::methodNamesOf(LabelResolverInterface::class));
        $this->assertNotContains(
            self::DESCRIPTION_ACCESSOR,
            self::methodNamesOf(ResolvedLabelProviderInterface::class)
        );
    }

    /**
     * @return list<string> every method the interface answers to, own and inherited, sorted
     */
    private static function methodNamesOf(string $interface): array
    {
        $names = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass($interface))->getMethods()
        );
        sort($names);

        return $names;
    }

    public function testAKeyWithANullOwnTitleFallsThroughToItsName(): void
    {
        $key = $this->createEntity(LabelEntityType::Key);
        $this->assertInstanceOf(KeyConfig::class, $key);

        $this->assertNull($key->getTitle());
        $this->assertSame($key->getName(), $this->resolver()->getTitle($key, self::LANGUAGE_DE));
    }

    public function testAStoreCollectionAndGroupTitleHasNoOwnTitleRung(): void
    {
        foreach (self::TITLELESS_TYPES as $entityType) {
            $entity = $this->createEntity($entityType);
            $entityId = (int) $entity->getId();
            $because = self::because($entityType);

            $this->writeLabel($entityType, $entityId, self::LANGUAGE_DE, self::TITLE_DE, null);
            $this->writeLabel($entityType, $entityId, self::LANGUAGE_EN, self::TITLE_EN, null);
            $this->assertSame(self::TITLE_DE, $this->resolver()->getTitle($entity, self::LANGUAGE_DE), $because);

            $this->removeLabel($entityType, $entityId, self::LANGUAGE_DE);
            $this->assertSame(self::TITLE_EN, $this->resolver()->getTitle($entity, self::LANGUAGE_DE), $because);

            $this->removeLabel($entityType, $entityId, self::LANGUAGE_EN);
            $this->assertSame($entity->getName(), $this->resolver()->getTitle($entity, self::LANGUAGE_DE), $because);
        }
    }

    public function testTheDescriptionChainEndsAtTheEntityDescriptionAndThenAtNull(): void
    {
        foreach (self::ALL_TYPES as $entityType) {
            $entity = $this->createEntity($entityType);
            $entityId = (int) $entity->getId();
            $because = self::because($entityType);

            $entity->setDescription(self::OWN_DESCRIPTION);

            $this->writeLabel($entityType, $entityId, self::LANGUAGE_DE, null, self::DESCRIPTION_DE);
            $this->writeLabel($entityType, $entityId, self::LANGUAGE_EN, null, self::DESCRIPTION_EN);
            $this->assertSame(
                self::DESCRIPTION_DE,
                $this->resolver()->getDescription($entity, self::LANGUAGE_DE),
                $because
            );

            $this->removeLabel($entityType, $entityId, self::LANGUAGE_DE);
            $this->assertSame(
                self::DESCRIPTION_EN,
                $this->resolver()->getDescription($entity, self::LANGUAGE_DE),
                $because
            );

            $this->removeLabel($entityType, $entityId, self::LANGUAGE_EN);
            $this->assertSame(
                self::OWN_DESCRIPTION,
                $this->resolver()->getDescription($entity, self::LANGUAGE_DE),
                $because
            );
        }
    }

    /**
     * CollectionConfig::$description is a non-nullable string defaulting to '', the other three
     * are nullable, so both forms of empty have to end the chain at null rather than at the name.
     */
    public function testADescriptionNeverFallsThroughToTheName(): void
    {
        foreach (self::ALL_TYPES as $entityType) {
            $entity = $this->createEntity($entityType);
            $because = self::because($entityType);

            // a fresh store, group and key carry a null description, a fresh collection carries ''
            $this->assertNull($this->resolver()->getDescription($entity, self::LANGUAGE_DE), $because);

            $entity->setDescription('');
            $this->assertNull($this->resolver()->getDescription($entity, self::LANGUAGE_DE), $because);

            $this->assertNotSame('', $entity->getName(), $because);
        }
    }

    /**
     * Title and description share one row, so one can be filled without the other: an empty title
     * on a row that carries a description must not stop the title chain there.
     */
    public function testARowWhoseTitleIsEmptyIsTreatedAsAbsent(): void
    {
        $group = $this->createEntity(LabelEntityType::Group);
        $this->assertInstanceOf(GroupConfig::class, $group);
        $groupId = (int) $group->getId();

        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_DE, null, self::DESCRIPTION_DE);
        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_EN, self::TITLE_EN, null);

        $title = $this->resolver()->getTitle($group, self::LANGUAGE_DE);
        $this->assertSame(self::TITLE_EN, $title, 'a NULL title must not stop the chain');
        $this->assertNotSame('', $title);

        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_DE, '', self::DESCRIPTION_DE);
        $this->assertSame(
            self::TITLE_EN,
            $this->resolver()->getTitle($group, self::LANGUAGE_DE),
            'an empty title is absent too'
        );

        // the description of the de row is still the one that answers
        $this->assertSame(self::DESCRIPTION_DE, $this->resolver()->getDescription($group, self::LANGUAGE_DE));
    }

    /**
     * The description chain ends at null, never at a readable value the title rung produced.
     */
    public function testADescriptionChainEndsAtNullRatherThanAtTheTitle(): void
    {
        $store = $this->createEntity(LabelEntityType::Store);
        $this->assertInstanceOf(StoreConfig::class, $store);
        $storeId = (int) $store->getId();

        $this->writeLabel(LabelEntityType::Store, $storeId, self::LANGUAGE_DE, self::TITLE_DE, null);

        $this->assertSame(self::TITLE_DE, $this->resolver()->getTitle($store, self::LANGUAGE_DE));
        $this->assertNull($this->resolver()->getDescription($store, self::LANGUAGE_DE));
    }

    public function testTheResolverIsResettableAndSeesALabelWrittenInTheSameRequest(): void
    {
        $resolver = $this->resolver();
        $this->assertInstanceOf(ResetInterface::class, $resolver, 'the kernel.reset tag needs reset()');

        $collection = $this->createEntity(LabelEntityType::Collection);
        $collectionId = (int) $collection->getId();

        $this->writeLabel(LabelEntityType::Collection, $collectionId, self::LANGUAGE_DE, self::TITLE_DE, null);
        $this->assertSame(self::TITLE_DE, $resolver->getTitle($collection, self::LANGUAGE_DE));

        $this->writeLabel(LabelEntityType::Collection, $collectionId, self::LANGUAGE_DE, self::TITLE_UPDATED, null);
        $this->assertSame(
            self::TITLE_UPDATED,
            $resolver->getTitle($collection, self::LANGUAGE_DE),
            'a write invalidates the held row'
        );
    }

    /**
     * Drives the real services_resetter rather than asserting the tag line in services.yaml, as
     * the relation cache's own reset test next door does.
     */
    public function testTheHeldRowsAreClearedAtTheKernelResetBoundary(): void
    {
        $container = Pimcore::getContainer();
        $this->assertTrue($container->has(LabelResolver::class));

        $group = $this->createEntity(LabelEntityType::Group);
        $groupId = (int) $group->getId();
        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_DE, self::TITLE_DE, null);

        $resolver = $this->resolver();
        $this->assertSame(self::TITLE_DE, $resolver->getTitle($group, self::LANGUAGE_DE));

        // changed behind the resolver's back, so that the DAO's invalidation does not fire
        Db::get()->executeStatement(
            'UPDATE `' . LabelDao::TABLE_NAME_LABELS . '` SET `title` = ?'
            . ' WHERE `entityType` = ? AND `entityId` = ? AND `language` = ?',
            [self::TITLE_UPDATED, LabelEntityType::Group->value, $groupId, self::LANGUAGE_DE]
        );

        $this->assertSame(
            self::TITLE_DE,
            $resolver->getTitle($group, self::LANGUAGE_DE),
            'precondition: the held row answers without reading again'
        );

        $container->get('services_resetter')->reset();

        $this->assertSame(
            self::TITLE_UPDATED,
            $resolver->getTitle($group, self::LANGUAGE_DE),
            'the kernel.reset tag must empty the held rows'
        );
    }

    /**
     * A load that throws must leave nothing held: the misses it would have recorded are
     * indistinguishable from "this entity has no label", so remembering them would turn one
     * transient database failure into a wrong label for the rest of the request.
     */
    public function testAFailedLoadHoldsNothingAndTheNextCallReadsAgain(): void
    {
        $group = $this->createEntity(LabelEntityType::Group);
        $groupId = (int) $group->getId();
        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_DE, self::TITLE_DE, null);

        $resolver = $this->resolver();
        $resolver->reset();

        $this->renameLabelTable(LabelDao::TABLE_NAME_LABELS, self::TABLE_HIDDEN);

        try {
            $resolver->getTitle($group, self::LANGUAGE_DE);
            $this->fail('the resolver has to surface the failed load');
        } catch (TableNotFoundException) {
            // the transient failure the resolver must not remember
        } finally {
            $this->renameLabelTable(self::TABLE_HIDDEN, LabelDao::TABLE_NAME_LABELS);
        }

        $this->assertSame(
            self::TITLE_DE,
            $resolver->getTitle($group, self::LANGUAGE_DE),
            'a failed load must not be held as a missing label'
        );
    }

    /**
     * A sub-group is an entity like any other: its label row has to be reached, and a sub-group
     * without one has to keep rendering its name.
     */
    public function testASubGroupResolvesItsLabelRowAndFallsBackToItsName(): void
    {
        $subGroup = $this->createEntity(LabelEntityType::SubGroup);
        $this->assertInstanceOf(SubGroupConfig::class, $subGroup);
        $subGroupId = (int) $subGroup->getId();

        $this->assertSame($subGroup->getName(), $this->resolver()->getTitle($subGroup, self::LANGUAGE_DE));
        $this->assertNull($this->resolver()->getStoredTitle($subGroup, self::LANGUAGE_DE));

        $this->writeLabel(LabelEntityType::SubGroup, $subGroupId, self::LANGUAGE_DE, self::TITLE_DE, null);
        $this->assertSame(self::TITLE_DE, $this->resolver()->getTitle($subGroup, self::LANGUAGE_DE));

        $this->writeLabel(
            LabelEntityType::SubGroup,
            $subGroupId,
            self::LANGUAGE_EN,
            null,
            self::DESCRIPTION_EN
        );
        $this->assertSame(
            self::DESCRIPTION_EN,
            $this->resolver()->getDescription($subGroup, self::LANGUAGE_DE),
            'a sub-group description reaches the fallback language like any other entity'
        );
    }

    /**
     * The point of the provenance signal. A key created with no title of its own has the technical
     * name written into its title column, so the stored title answers while nothing was ever
     * labelled - which is exactly the false positive a caller deciding "do not translate this
     * again" must not take.
     */
    public function testOnlyALabelRowIsReportedAsOneEvenWhereTheTitleColumnAnswers(): void
    {
        $key = $this->createEntity(LabelEntityType::Key);
        $this->assertInstanceOf(KeyConfig::class, $key);
        $keyId = (int) $key->getId();

        $nothingStored = $this->resolver()->resolveTitle($key, self::LANGUAGE_DE);
        $this->assertNull($nothingStored->getValue());
        $this->assertFalse($nothingStored->isFromLabelRow());

        // what the create path writes for a key whose title was left null
        $key->setTitle($key->getName());
        $fromColumn = $this->resolver()->resolveTitle($key, self::LANGUAGE_DE);
        $this->assertSame($key->getName(), $fromColumn->getValue(), 'the title column still answers');
        $this->assertFalse(
            $fromColumn->isFromLabelRow(),
            'the title column is a legacy rung, not a label anybody wrote'
        );

        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_DE, self::TITLE_DE, null);
        $fromRow = $this->resolver()->resolveTitle($key, self::LANGUAGE_DE);
        $this->assertSame(self::TITLE_DE, $fromRow->getValue());
        $this->assertTrue($fromRow->isFromLabelRow());
    }

    /**
     * A row reached through the fallback chain is still a row: the signal says where the string
     * came from, not whether it came from the language that was asked for.
     */
    public function testARowReachedThroughTheFallbackChainCountsAsALabelRow(): void
    {
        $group = $this->createEntity(LabelEntityType::Group);
        $groupId = (int) $group->getId();

        $this->writeLabel(LabelEntityType::Group, $groupId, self::LANGUAGE_EN, self::TITLE_EN, self::DESCRIPTION_EN);

        $title = $this->resolver()->resolveTitle($group, self::LANGUAGE_DE_AT);
        $this->assertSame(self::TITLE_EN, $title->getValue());
        $this->assertTrue($title->isFromLabelRow());

        $description = $this->resolver()->resolveDescription($group, self::LANGUAGE_DE_AT);
        $this->assertSame(self::DESCRIPTION_EN, $description->getValue());
        $this->assertTrue($description->isFromLabelRow());
    }

    /**
     * The description has the same three rungs, and its own column is the one that is not a label.
     */
    public function testADescriptionFromTheEntityColumnIsNotReportedAsALabelRow(): void
    {
        $collection = $this->createEntity(LabelEntityType::Collection);
        $collectionId = (int) $collection->getId();

        $this->assertFalse($this->resolver()->resolveDescription($collection, self::LANGUAGE_DE)->isFromLabelRow());

        $collection->setDescription(self::OWN_DESCRIPTION);
        $fromColumn = $this->resolver()->resolveDescription($collection, self::LANGUAGE_DE);
        $this->assertSame(self::OWN_DESCRIPTION, $fromColumn->getValue());
        $this->assertFalse($fromColumn->isFromLabelRow());

        $this->writeLabel(
            LabelEntityType::Collection,
            $collectionId,
            self::LANGUAGE_DE,
            null,
            self::DESCRIPTION_DE
        );
        $fromRow = $this->resolver()->resolveDescription($collection, self::LANGUAGE_DE);
        $this->assertSame(self::DESCRIPTION_DE, $fromRow->getValue());
        $this->assertTrue($fromRow->isFromLabelRow());
    }

    /**
     * The convenience accessors are the value of the resolved answer and nothing else, so the two
     * cannot drift apart.
     */
    public function testTheAccessorsAreTheValueOfTheResolvedAnswer(): void
    {
        $key = $this->createEntity(LabelEntityType::Key);
        $this->assertInstanceOf(KeyConfig::class, $key);
        $key->setTitle(self::OWN_TITLE);
        $key->setDescription(self::OWN_DESCRIPTION);
        $keyId = (int) $key->getId();

        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE_EN, self::TITLE_EN, self::DESCRIPTION_EN);

        foreach ([self::LANGUAGE_DE, self::LANGUAGE_FR] as $language) {
            $this->assertSame(
                $this->resolver()->resolveTitle($key, $language)->getValue(),
                $this->resolver()->getStoredTitle($key, $language),
                self::because(LabelEntityType::Key)
            );
            $this->assertSame(
                $this->resolver()->resolveDescription($key, $language)->getValue(),
                $this->resolver()->getDescription($key, $language),
                self::because(LabelEntityType::Key)
            );
        }

        $this->assertInstanceOf(ResolvedLabel::class, $this->resolver()->resolveTitle($key, self::LANGUAGE_DE));
    }

    private function assertBothTitlesAre(
        string $expected,
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity
    ): void {
        $this->assertSame($expected, $this->resolver()->getStoredTitle($entity, self::LANGUAGE_DE));
        $this->assertSame($expected, $this->resolver()->getTitle($entity, self::LANGUAGE_DE));
    }

    private static function because(LabelEntityType $entityType): string
    {
        return 'of a ' . $entityType->value;
    }

    private function resolver(): LabelResolver
    {
        return Pimcore::getContainer()->get(LabelResolver::class);
    }

    private function removeLabel(LabelEntityType $entityType, int $entityId, string $language): void
    {
        Label::getByEntity($entityType, $entityId, $language)?->delete();
    }

    private function renameLabelTable(string $from, string $to): void
    {
        Db::get()->executeStatement('RENAME TABLE `' . $from . '` TO `' . $to . '`');
    }
}
