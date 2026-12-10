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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Pimcore;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField as EncryptedFieldDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Geopoint;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\MultiValue as MultiValueDefinition;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine;
use Pimcore\Model\DataObject\Classificationstore\Engine\EngineResolver;
use Pimcore\Model\DataObject\Csstore;
use Pimcore\Model\DataObject\Data\EncryptedField;
use Pimcore\Model\DataObject\Data\GeoCoordinates;
use Pimcore\Model\DataObject\Data\MultiValue as MultiValueEntry;
use ReflectionClass;

/**
 * The document engine: one row per object, field and group, the presence of that row being what
 * makes the group active, and a save that writes only the groups whose document changed.
 *
 * @group model.datatype.classificationstore
 */
class DocumentEngineTest extends AbstractBatchedRelationTest
{
    use SnapshotIsolationTrait;

    private const FIELDNAME = 'csstore';

    private const DOCUMENT_ENGINE = 'document';

    private const EMPTY_DOCUMENT = '{}';

    private const DEFAULT_LANGUAGE = 'default';

    private const BULK_KEY_COUNT = 300;

    private const BULK_LANGUAGES = [self::DEFAULT_LANGUAGE, 'en', 'de'];

    /**
     * 900 values in one group are one document, so the write is a single statement; the budget is
     * the one the EAV engine's diff-based save is held to, kept so the two are comparable.
     */
    private const WRITE_STATEMENT_BUDGET = 10;

    private const VALUE_1 = 'one';

    private const VALUE_2 = 'two';

    private const VALUE_3 = 'three';

    private const SECRET = 'a-secret-nobody-may-read';

    private const OTHER_SECRET = 'another-secret-nobody-may-read';

    private const LATITUDE = 48.208174;

    private const LONGITUDE = 16.373819;

    private Classificationstore\GroupConfig $groupA;

    private Classificationstore\GroupConfig $groupB;

    private Classificationstore\KeyConfig $key1;

    private Classificationstore\KeyConfig $key2;

    private Classificationstore\KeyConfig $key3;

    private ?Classificationstore\CollectionConfig $collection = null;

    private Csstore $object;

    protected function getStoreEngine(): ?string
    {
        return self::DOCUMENT_ENGINE;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->groupA = $this->createGroup('doc_a');
        $this->groupB = $this->createGroup('doc_b');
        $this->key1 = $this->createKey('doc_k1');
        $this->key2 = $this->createKey('doc_k2');
        $this->key3 = $this->createKey('doc_k3');

        $this->assignKey($this->groupA, $this->key1, 0);
        $this->assignKey($this->groupA, $this->key2, 1);
        $this->assignKey($this->groupB, $this->key3, 0);

        $this->collection = new Classificationstore\CollectionConfig();
        $this->collection->setStoreId($this->getStoreId());
        $this->collection->setName('doc_collection_' . uniqid());
        $this->collection->save();

        $collectionRelation = new Classificationstore\CollectionGroupRelation();
        $collectionRelation->setColId($this->collection->getId());
        $collectionRelation->setGroupId($this->groupA->getId());
        $collectionRelation->save();

        $this->object = new Csstore();
        $this->object->setParentId(1);
        $this->object->setKey('document-engine');
        $this->object->setPublished(true);

        $store = $this->object->getCsstore();
        $store->setLocalizedKeyValue($this->groupA->getId(), $this->key1->getId(), self::VALUE_1);
        $store->setLocalizedKeyValue($this->groupA->getId(), $this->key2->getId(), self::VALUE_2);
        $this->object->save();
    }

    protected function tearDown(): void
    {
        $this->collection?->delete();
        $this->collection = null;

        parent::tearDown();
    }

    /**
     * The store resolves to the document engine, which is the precondition of everything below -
     * otherwise the counts and the rows asserted here would be the EAV engine's.
     */
    public function testTheStoreRunsOnTheDocumentEngine(): void
    {
        $this->assertInstanceOf(
            DocumentEngine::class,
            Pimcore::getContainer()->get(EngineResolver::class)->resolveForStore($this->getStoreId())
        );

        $this->assertFalse(
            (new ReflectionClass(Classificationstore\Dao::class))->hasMethod('persistDocuments'),
            'the Dao holds no write path of its own, so the statements counted came from the engine'
        );
    }

    /**
     * The presence of a row is the active group: a group activated without a value stores the
     * empty document, and deactivating it deletes the row. No group table is involved.
     */
    public function testActivatingAndDeactivatingAGroupIsTheRowItself(): void
    {
        $this->saveStore(function (Classificationstore $store): void {
            $store->setActiveGroups($store->getActiveGroups() + [$this->groupB->getId() => true]);
        });

        $this->assertSame(self::EMPTY_DOCUMENT, $this->storedDocument($this->groupB->getId()));
        $this->assertSame(
            [$this->groupA->getId(), $this->groupB->getId()],
            $this->storedGroupIds()
        );

        $this->assertArrayHasKey(
            $this->groupB->getId(),
            $this->reloadStore()->getActiveGroups(),
            'a group whose document is empty is still active'
        );

        $this->saveStore(function (Classificationstore $store): void {
            $store->setActiveGroups([$this->groupA->getId() => true]);
        });

        $this->assertSame([$this->groupA->getId()], $this->storedGroupIds());
        $this->assertNull($this->storedDocument($this->groupB->getId()));
    }

    public function testChangingTheCollectionMapping(): void
    {
        $collectionId = $this->collection->getId();

        // a mapping change alone does not mark the store dirty, so the save has to run regardless
        $this->saveStore(function (Classificationstore $store) use ($collectionId): void {
            $store->setGroupCollectionMapping($this->groupA->getId(), $collectionId);
        }, true);

        $this->assertSame($collectionId, $this->storedCollectionId($this->groupA->getId()));
        $this->assertSame(
            [$this->groupA->getId() => $collectionId],
            $this->reloadStore()->getGroupCollectionMappings()
        );

        $this->saveStore(function (Classificationstore $store): void {
            $store->setGroupCollectionMappings([]);
        }, true);

        $this->assertNull($this->storedCollectionId($this->groupA->getId()));
        $this->assertSame([], $this->reloadStore()->getGroupCollectionMappings());
    }

    /**
     * A group that belongs to a collection needs no placeholder value of any kind - the row is
     * already there - and a mapping that an inheritable parent answers is not written on the child.
     */
    public function testAnInheritedCollectionMappingIsNotWrittenOnTheChild(): void
    {
        $collectionId = $this->collection->getId();
        $groupId = $this->groupA->getId();

        $parent = new DataObject\Csstorelocalized();
        $parent->setParentId(1);
        $parent->setKey('document-engine-parent');
        $parent->setPublished(true);
        $parent->getCsstore()->setLocalizedKeyValue($groupId, $this->key1->getId(), self::VALUE_1);
        $parent->getCsstore()->setGroupCollectionMapping($groupId, $collectionId);
        $parent->save();

        $child = new DataObject\Csstorelocalized();
        $child->setParentId($parent->getId());
        $child->setKey('document-engine-child');
        $child->setPublished(true);
        $child->getCsstore()->setLocalizedKeyValue($groupId, $this->key1->getId(), self::VALUE_2);
        $child->getCsstore()->setGroupCollectionMapping($groupId, $collectionId);
        $child->save();

        $table = 'object_classificationstore_doc_' . $child->getClass()->getId();
        $storedOnTheChild = Db::get()->fetchOne(
            'SELECT `collectionId` FROM `' . $table . '` WHERE `id` = ? AND `fieldname` = ? AND `groupId` = ?',
            [$child->getId(), self::FIELDNAME, $groupId]
        );

        $this->assertNull($storedOnTheChild, 'the mapping the parent already answers is not stored on the child');
        $this->assertSame(
            $collectionId,
            (int) Db::get()->fetchOne(
                'SELECT `collectionId` FROM `' . $table . '` WHERE `id` = ? AND `fieldname` = ? AND `groupId` = ?',
                [$parent->getId(), self::FIELDNAME, $groupId]
            ),
            'the parent, which has no inheritable parent of its own, stores it'
        );

        $reloaded = DataObject\Csstorelocalized::getById($child->getId(), ['force' => true]);

        $this->assertSame(
            $collectionId,
            DataObject\Service::useInheritedValues(
                true,
                static fn (): ?int => $reloaded->getCsstore()->getGroupCollectionMapping($groupId)
            ),
            'the child still reports the mapping, through the parent'
        );
    }

    public function testASaveWithoutDirtyFieldsIssuesNoStatement(): void
    {
        $store = $this->reloadStore();

        $this->startMeasurement();
        $store->save();

        codecept_debug('[document] save without dirty fields: ' . $this->countStatements() . ' statements');

        $this->assertSame(
            0,
            $this->countStatements(),
            'the dirty-field early return skips the whole save, including the re-read'
        );
    }

    public function testAnUnchangedSaveWithoutDirtyDetectionWritesNothing(): void
    {
        $store = $this->reloadStore();

        DataObject::disableDirtyDetection();

        try {
            $this->startMeasurement();
            $store->save();
        } finally {
            DataObject::enableDirtyDetection();
        }

        codecept_debug(
            '[document] unchanged save without dirty detection: ' . $this->countReadStatements()
            . ' reads, ' . $this->countWriteStatements() . ' writes'
        );

        $this->assertGreaterThan(0, $this->countReadStatements(), 'the diff reads the stored documents back');
        $this->assertSame(0, $this->countWriteStatements(), 'an unchanged store writes nothing');
    }

    /**
     * One changed value rewrites its own group's document - that is what one document per group
     * means - and leaves the document of the other group byte for byte as it was.
     */
    public function testChangingOneValueWritesOneGroupAndLeavesTheOtherUntouched(): void
    {
        $keyConfigs = $this->seedBulkKeys();
        $untouchedBefore = $this->storedDocument($this->groupA->getId());

        $store = $this->reloadStore();
        $store->setLocalizedKeyValue($this->groupB->getId(), $keyConfigs[0]->getId(), 'second');

        $this->startMeasurement();
        $store->save();

        codecept_debug(
            '[document] one changed value of ' . (self::BULK_KEY_COUNT * count(self::BULK_LANGUAGES))
            . ': ' . $this->countWriteStatements() . ' writes, budget ' . self::WRITE_STATEMENT_BUDGET
        );

        $this->assertLessThan(
            self::WRITE_STATEMENT_BUDGET,
            $this->countWriteStatements(),
            'one changed value out of 900 must stay inside the budget the EAV engine is held to'
        );

        $this->assertSame(
            $untouchedBefore,
            $this->storedDocument($this->groupA->getId()),
            'the document of the group that did not change is not rewritten'
        );
    }

    /**
     * The document is canonical, which is what makes the comparison above possible: the same items
     * reached in another order serialize to the very same string.
     */
    public function testTheSameItemsSerializeToTheSameDocumentWhateverTheirOrder(): void
    {
        $groupId = $this->groupA->getId();

        $this->saveStore(function (Classificationstore $store) use ($groupId): void {
            $store->setItems([]);
            $store->setLocalizedKeyValue($groupId, $this->key1->getId(), self::VALUE_1, 'en');
            $store->setLocalizedKeyValue($groupId, $this->key1->getId(), self::VALUE_1, self::DEFAULT_LANGUAGE);
            $store->setLocalizedKeyValue($groupId, $this->key2->getId(), self::VALUE_2);
        }, true);

        $oneOrder = $this->storedDocument($groupId);

        // the second round has to be a write, not a save the diff skips, or the two strings would
        // be equal because nothing was written rather than because they serialize alike
        $this->saveStore(function (Classificationstore $store) use ($groupId): void {
            $store->setItems([]);
            $store->setLocalizedKeyValue($groupId, $this->key2->getId(), self::VALUE_3);
        }, true);

        $this->assertNotSame($oneOrder, $this->storedDocument($groupId));

        $this->saveStore(function (Classificationstore $store) use ($groupId): void {
            $store->setItems([]);
            $store->setLocalizedKeyValue($groupId, $this->key2->getId(), self::VALUE_2);
            $store->setLocalizedKeyValue($groupId, $this->key1->getId(), self::VALUE_1, self::DEFAULT_LANGUAGE);
            $store->setLocalizedKeyValue($groupId, $this->key1->getId(), self::VALUE_1, 'en');
        }, true);

        $this->assertSame($oneOrder, $this->storedDocument($groupId));
        $this->assertStringNotContainsString(' ', (string) $oneOrder, 'the document carries no whitespace');
    }

    /**
     * The save decides against what the table holds rather than against the snapshot its
     * transaction opened with, so a document another connection committed in between is overwritten
     * rather than mistaken for the one this save is about to write.
     *
     * MariaDB >= 11.6.2 enables innodb_snapshot_isolation by default: there the locking read of the save is
     * rejected instead (error 1020), and the other transaction's value is all that remains once the save's
     * transaction is rolled back.
     */
    public function testAValueCommittedAfterTheSnapshotIsStillOverwritten(): void
    {
        $groupId = $this->groupA->getId();
        $connection = Db::get();
        $otherConnection = $this->openSecondConnection();
        $snapshotIsolation = $this->isSnapshotIsolationEnforced($connection);

        $store = $this->reloadStore();
        $store->setLocalizedKeyValue($groupId, $this->key2->getId(), 'changed');

        $connection->beginTransaction();

        try {
            // establishes the snapshot of this transaction
            $ownDocument = $this->grabDocument($connection, $groupId);
            $this->assertStringContainsString(self::VALUE_1, (string) $ownDocument);

            $otherConnection->update(
                $this->getDocumentTableName(),
                ['`values`' => self::EMPTY_DOCUMENT],
                ['id' => $this->object->getId(), 'fieldname' => self::FIELDNAME, 'groupId' => $groupId]
            );

            $this->assertSame(self::EMPTY_DOCUMENT, $this->grabDocument($otherConnection, $groupId));
            $this->assertSame(
                $ownDocument,
                $this->grabDocument($connection, $groupId),
                'the snapshot of this transaction still reports the document it read first'
            );

            if ($snapshotIsolation) {
                $this->assertRejectedBySnapshotIsolation(static fn () => $store->save());
            } else {
                $store->save();

                $connection->commit();
            }
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $otherConnection->close();
        }

        if ($snapshotIsolation) {
            $this->assertSame(
                self::EMPTY_DOCUMENT,
                $this->storedDocument($groupId),
                'the rejected save left the document the other transaction committed alone'
            );

            return;
        }

        $reloaded = $this->reloadStore();

        $this->assertSame(
            self::VALUE_1,
            $reloaded->getLocalizedKeyValue($groupId, $this->key1->getId()),
            'the concurrently emptied document was overwritten, not skipped'
        );
        $this->assertSame('changed', $reloaded->getLocalizedKeyValue($groupId, $this->key2->getId()));
    }

    /**
     * The primary key of the EAV value table reads the language under a case-insensitive collation,
     * so two spellings of one language are one value there. The document reproduces that: the last
     * of them is kept, with its own spelling.
     */
    public function testLanguageAliasesKeepTheLastEntry(): void
    {
        $groupId = $this->groupA->getId();

        $this->saveStore(function (Classificationstore $store) use ($groupId): void {
            $store->setItems([$groupId => [$this->key1->getId() => ['EN' => 'uppercase', 'en' => 'lowercase']]]);
        });

        $reloaded = $this->reloadStore();

        $this->assertSame('lowercase', $reloaded->getLocalizedKeyValue($groupId, $this->key1->getId(), 'en'));
        $this->assertStringNotContainsString('uppercase', (string) $this->storedDocument($groupId));

        $this->saveStore(function (Classificationstore $store) use ($groupId): void {
            $store->setItems([$groupId => [$this->key1->getId() => ['EN' => 'uppercase']]]);
        });

        $this->assertStringContainsString('"EN"', (string) $this->storedDocument($groupId));
        $this->assertStringNotContainsString('lowercase', (string) $this->storedDocument($groupId));
    }

    public function testDeletingTheObjectRemovesEveryDocumentOfIt(): void
    {
        $this->saveStore(function (Classificationstore $store): void {
            $store->setLocalizedKeyValue($this->groupB->getId(), $this->key3->getId(), self::VALUE_3);
        });

        $this->assertCount(2, $this->storedGroupIds());

        $objectId = $this->object->getId();
        $this->object->delete();

        $this->assertSame(
            0,
            (int) Db::get()->fetchOne(
                'SELECT COUNT(*) FROM `' . $this->getDocumentTableName() . '` WHERE `id` = ?',
                [$objectId]
            )
        );
    }

    /**
     * Deleting a store removes the documents of every class whose group belongs to it, and leaves
     * the documents of another store where they are.
     */
    public function testDeletingAStoreRemovesOnlyItsOwnDocuments(): void
    {
        $otherStore = new Classificationstore\StoreConfig();
        $otherStore->setName('doc_other_store_' . uniqid());
        $otherStore->setEngine(self::DOCUMENT_ENGINE);
        $otherStore->save();

        try {
            $engine = Pimcore::getContainer()->get(EngineResolver::class)->getEngines()[self::DOCUMENT_ENGINE];
            $engine->deleteStoreValues((int) $otherStore->getId());

            $this->assertCount(
                1,
                $this->storedGroupIds(),
                'the documents of another store are not touched'
            );

            $engine->deleteStoreValues($this->getStoreId());

            $this->assertSame([], $this->storedGroupIds());
        } finally {
            $otherStore->delete();
        }
    }

    /**
     * The sweep removes the documents of a field name the class definition no longer carries, and
     * leaves the ones it does.
     */
    public function testCleanupRemovesTheDocumentsOfFieldsThatNoLongerExist(): void
    {
        $table = $this->getDocumentTableName();

        Db::get()->insert($table, [
            'id' => $this->object->getId(),
            'fieldname' => 'csgone',
            'groupId' => $this->groupB->getId(),
            '`values`' => self::EMPTY_DOCUMENT,
        ]);

        Pimcore::getContainer()->get(EngineResolver::class)->getEngines()[self::DOCUMENT_ENGINE]->cleanup();

        $this->assertSame(
            0,
            (int) Db::get()->fetchOne('SELECT COUNT(*) FROM `' . $table . '` WHERE `fieldname` = ?', ['csgone'])
        );
        $this->assertCount(1, $this->storedGroupIds(), 'the documents of the field that exists stay');
    }

    /**
     * Deleting a group configuration destroys its stored values, through the cascading foreign key
     * the document table declares - the same outcome the EAV engine's group table produces.
     */
    public function testDeletingAGroupConfigRemovesItsDocuments(): void
    {
        $this->saveStore(function (Classificationstore $store): void {
            $store->setLocalizedKeyValue($this->groupB->getId(), $this->key3->getId(), self::VALUE_3);
        });

        $this->assertCount(2, $this->storedGroupIds());

        $groupBId = $this->groupB->getId();
        $this->groupB->delete();

        $this->assertSame([$this->groupA->getId()], $this->storedGroupIds());
        $this->assertNull($this->storedDocument($groupBId));
    }

    /**
     * The `encryptedField` marshaller is the one carve-out from storing normalized data: it
     * encrypts, so skipping it would write the secret into the document in cleartext.
     */
    public function testAnEncryptedValueIsNotReadableInTheDocument(): void
    {
        [$encryptedKey, $delegate] = $this->createEncryptedKey('doc_secret');
        $groupId = $this->groupA->getId();

        $this->storeSecret($encryptedKey, $delegate, self::SECRET);

        $this->assertStringNotContainsString(
            self::SECRET,
            (string) $this->storedDocument($groupId),
            'the cleartext must not be readable in the stored document'
        );

        $loaded = $this->reloadStore()->getLocalizedKeyValue($groupId, $encryptedKey->getId());

        $this->assertInstanceOf(EncryptedField::class, $loaded);
        $this->assertSame(self::SECRET, $loaded->getPlain());
    }

    /**
     * Encryption draws a fresh salt per call, so a group holding a secret would serialize to a
     * different string on every save and the comparison would call it changed. An unchanged value
     * keeps the string the document already holds, so the save still writes nothing.
     */
    public function testAnUnchangedEncryptedValueIsNotRewritten(): void
    {
        [$encryptedKey, $delegate] = $this->createEncryptedKey('doc_secret_unchanged');
        $groupId = $this->groupA->getId();

        $this->storeSecret($encryptedKey, $delegate, self::SECRET);
        $storedBefore = $this->storedDocument($groupId);

        $store = $this->reloadStore();

        DataObject::disableDirtyDetection();

        try {
            $this->startMeasurement();
            $store->save();
        } finally {
            DataObject::enableDirtyDetection();
        }

        $this->assertSame(
            0,
            $this->countWriteStatements(),
            'an unchanged save writes nothing, the secret included'
        );
        $this->assertSame(
            $storedBefore,
            $this->storedDocument($groupId),
            'the stored ciphertext is kept rather than drawn again'
        );
        $this->assertSame(
            self::SECRET,
            $this->reloadStore()->getLocalizedKeyValue($groupId, $encryptedKey->getId())->getPlain()
        );
    }

    /**
     * The same, seen from the other side: a group that holds a secret is not rewritten because
     * another group changed.
     */
    public function testChangingAnotherGroupLeavesAnEncryptedDocumentUntouched(): void
    {
        [$encryptedKey, $delegate] = $this->createEncryptedKey('doc_secret_untouched');
        $groupId = $this->groupA->getId();

        $this->storeSecret($encryptedKey, $delegate, self::SECRET);
        $storedBefore = $this->storedDocument($groupId);

        $this->saveStore(function (Classificationstore $store): void {
            $store->setLocalizedKeyValue($this->groupB->getId(), $this->key3->getId(), self::VALUE_3);
        });

        $this->assertSame(
            $storedBefore,
            $this->storedDocument($groupId),
            'the document of the group that holds the secret is left byte for byte as it was'
        );
        $this->assertSame(
            self::VALUE_3,
            $this->reloadStore()->getLocalizedKeyValue($this->groupB->getId(), $this->key3->getId())
        );
    }

    /**
     * A secret that did change is written as it was just encrypted - with a fresh salt, so the same
     * cleartext stored twice is not two identical strings.
     */
    public function testAChangedEncryptedValueIsRewrittenWithAFreshEncryption(): void
    {
        [$encryptedKey, $delegate] = $this->createEncryptedKey('doc_secret_changed');
        $groupId = $this->groupA->getId();

        $this->storeSecret($encryptedKey, $delegate, self::SECRET);
        $storedBefore = $this->storedDocument($groupId);

        $this->storeSecret($encryptedKey, $delegate, self::OTHER_SECRET);

        $this->assertNotSame($storedBefore, $this->storedDocument($groupId));
        $this->assertStringNotContainsString(self::OTHER_SECRET, (string) $this->storedDocument($groupId));
        $this->assertSame(
            self::OTHER_SECRET,
            $this->reloadStore()->getLocalizedKeyValue($groupId, $encryptedKey->getId())->getPlain()
        );

        // the very same cleartext stored again is a change like any other, so it is written, and
        // the randomized encryption it is written with makes it a different string
        $this->storeSecret($encryptedKey, $delegate, self::SECRET);

        $this->assertNotSame(
            $storedBefore,
            $this->storedDocument($groupId),
            'the secret was encrypted again rather than restored to the string it first had'
        );
        $this->assertSame(
            self::SECRET,
            $this->reloadStore()->getLocalizedKeyValue($groupId, $encryptedKey->getId())->getPlain()
        );
    }

    /**
     * A key of a wrapper type reports its own field type, so the check that decides whether a value
     * is marshalled has to look through it: a secret stored through a `multiValue` key reaches the
     * document through the inner type's marshaller as well, rather than as normalized data.
     */
    public function testASecretStoredThroughAMultiValueKeyIsNotReadableInTheDocument(): void
    {
        [$multiValueKey, $delegate] = $this->createEncryptedMultiValueKey('doc_mv_secret');
        $groupId = $this->groupA->getId();

        $this->saveStore(function (Classificationstore $store) use ($groupId, $multiValueKey, $delegate): void {
            $store->setKeyValues($groupId, $multiValueKey->getId(), [
                new MultiValueEntry(new EncryptedField($delegate, self::SECRET), null, null, 0),
            ]);
        });

        $document = (string) $this->storedDocument($groupId);

        $this->assertStringNotContainsString(
            self::SECRET,
            $document,
            'the cleartext of a wrapped secret must not be readable in the stored document'
        );

        $values = $this->reloadStore()->getKeyValues($groupId, $multiValueKey->getId());

        $this->assertCount(1, $values);
        $this->assertInstanceOf(EncryptedField::class, $values[0]);
        $this->assertSame(self::SECRET, $values[0]->getPlain());
    }

    /**
     * A STRUCTURED secret stored through a `multiValue` key, which is the case the test above cannot
     * reach: it stores strings, and a string is a scalar the encryption takes as it stands.
     *
     * The `encryptedField` marshaller encrypts a scalar and hands anything else to the marshaller of
     * its delegate, of which a `geopoint` has none - so such a value is wrapped in the engine's
     * `{"_csJson":...}` envelope to make it a scalar first. That decision is about the VALUE, so it
     * has to be put to the definition that answers for the value: asked of the `multiValue` wrapper
     * the value sits in, it answered "not an encryptedField, no envelope", the coordinates reached
     * the encryption as an array and were stored as two null columns - the value lost with no error.
     */
    public function testAStructuredSecretStoredThroughAMultiValueKeyKeepsTheEnvelopeItNeeds(): void
    {
        [$multiValueKey, $delegate] = $this->createEncryptedMultiValueKey('doc_mv_geo_secret', new Geopoint());
        $groupId = $this->groupA->getId();

        $this->saveStore(function (Classificationstore $store) use ($groupId, $multiValueKey, $delegate): void {
            $store->setKeyValues($groupId, $multiValueKey->getId(), [
                new MultiValueEntry(
                    new EncryptedField($delegate, new GeoCoordinates(self::LATITUDE, self::LONGITUDE)),
                    null,
                    null,
                    0
                ),
            ]);
        });

        $document = (string) $this->storedDocument($groupId);

        $this->assertStringNotContainsString(
            (string) self::LATITUDE,
            $document,
            'the coordinates of a wrapped secret must not be readable in the stored document'
        );
        $this->assertTrue(
            $this->entryClaimsAnEnvelope($groupId, (int) $multiValueKey->getId()),
            'the entry says that what it holds is an envelope, which is how the read knows to open it'
        );

        $values = $this->reloadStore()->getKeyValues($groupId, $multiValueKey->getId());

        $this->assertCount(1, $values);
        $this->assertInstanceOf(EncryptedField::class, $values[0]);

        $plain = $values[0]->getPlain();

        $this->assertInstanceOf(GeoCoordinates::class, $plain, 'the structured secret came back as a value');
        $this->assertSame(self::LATITUDE, $plain->getLatitude());
        $this->assertSame(self::LONGITUDE, $plain->getLongitude());
    }

    /**
     * The INVERSE WRAPPER ORDER of the test above: an `encryptedField` whose delegate is a
     * `multiValue` wrapping a `geopoint`. Nothing refuses it either - `multiValue` is an accepted
     * delegate type - and the envelope decision has to come out the same way, because what reaches
     * the encryption is just as structured.
     *
     * It did not. The decision asked whether the delegate has a classification store marshaller,
     * and a `multiValue` has one: the engine concluded the coordinates would be packed into the two
     * value columns and wrote no envelope. The `multiValue` marshaller packs nothing of its own
     * though - it hands the value to the marshaller of its inner type, of which a `geopoint` has
     * none - so it handed the coordinates back as an array-valued column and
     * {@see \Pimcore\DataObject\ClassificationstoreDataMarshaller\EncryptedField::encrypt()} cast
     * them to the string `'Array'`. The question is now put to the whole delegate chain,
     * {@see Classificationstore\Service::marshallerPacksIntoValueColumns()}.
     */
    public function testAStructuredSecretWrappedTheOtherWayAroundKeepsTheEnvelopeItNeeds(): void
    {
        [$encryptedKey, $innerWrapper] = $this->createMultiValueDelegatedEncryptedKey('doc_geo_secret_mv');
        $groupId = $this->groupA->getId();

        $this->saveStore(function (Classificationstore $store) use ($groupId, $encryptedKey, $innerWrapper): void {
            $store->setLocalizedKeyValue(
                $groupId,
                $encryptedKey->getId(),
                new EncryptedField($innerWrapper, new GeoCoordinates(self::LATITUDE, self::LONGITUDE))
            );
        });

        $document = (string) $this->storedDocument($groupId);

        $this->assertStringNotContainsString(
            (string) self::LATITUDE,
            $document,
            'the coordinates of a wrapped secret must not be readable in the stored document'
        );
        $this->assertStringNotContainsString(
            'Array',
            $document,
            'and must not have been cast to the string an array becomes on its way into the encryption'
        );
        $this->assertTrue(
            $this->entryClaimsAnEnvelope($groupId, (int) $encryptedKey->getId()),
            'the entry says that what it holds is an envelope, which is how the read knows to open it'
        );

        $value = $this->reloadStore()->getLocalizedKeyValue($groupId, $encryptedKey->getId());

        $this->assertInstanceOf(EncryptedField::class, $value);

        $plain = $value->getPlain();

        $this->assertInstanceOf(GeoCoordinates::class, $plain, 'the structured secret came back as a value');
        $this->assertSame(self::LATITUDE, $plain->getLatitude());
        $this->assertSame(self::LONGITUDE, $plain->getLongitude());
    }

    /**
     * A `multiValue` wrapping a `multiValue` wrapping an `encryptedField`: nothing refuses such a
     * definition, so the boundary that answers "which definition answers for the value" has to
     * unwrap the whole chain. Resolving one layer alone answered it with a `multiValue`, the engine
     * concluded the value does not reach the document through a marshaller, and the SECRET WAS
     * STORED IN CLEARTEXT.
     */
    public function testASecretStoredThroughNestedMultiValueWrappersIsStillEncrypted(): void
    {
        [$nestedKey, $delegate] = $this->createNestedEncryptedMultiValueKey('doc_nested_secret');
        $groupId = $this->groupA->getId();

        $this->saveStore(function (Classificationstore $store) use ($groupId, $nestedKey, $delegate): void {
            $store->setKeyValues($groupId, $nestedKey->getId(), [
                new MultiValueEntry(new EncryptedField($delegate, self::SECRET), null, null, 0),
            ]);
        });

        $this->assertStringNotContainsString(
            self::SECRET,
            (string) $this->storedDocument($groupId),
            'the cleartext of a secret behind two wrappers must not be readable in the stored document'
        );

        $values = $this->reloadStore()->getKeyValues($groupId, $nestedKey->getId());

        $this->assertCount(1, $values);
        $this->assertInstanceOf(EncryptedField::class, $values[0]);
        $this->assertSame(self::SECRET, $values[0]->getPlain());
    }

    /**
     * A `multiValue` key whose definition blob names NO inner type. The loader builds a delegate-less
     * wrapper for it rather than refusing the blob, and the capability check accepts it on either
     * engine on the strength of its normalizing the plain value unchanged - so the wrapper has to
     * normalize it unchanged. Answering null instead stored nothing and read nothing back, losing
     * every value of such a key with no error anywhere.
     */
    public function testAKeyWithNoInnerTypeStoresAndReadsBackThePlainValuesItWasGiven(): void
    {
        $definition = new MultiValueDefinition();

        $keyConfig = $this->createKey('doc_mv_no_inner', true, $definition);
        $this->assignKey($this->groupA, $keyConfig, 4);
        $groupId = $this->groupA->getId();

        $storedDefinition = (array) json_decode((string) $keyConfig->getDefinition(), true);

        $this->assertNull(
            $storedDefinition['delegateDatatype'] ?? null,
            'the key is stored with no inner type, which is the definition this test is about'
        );

        $this->saveStore(function (Classificationstore $store) use ($groupId, $keyConfig): void {
            $store->setKeyValues($groupId, $keyConfig->getId(), [
                new MultiValueEntry('plain', null, null, 0),
            ]);
        });

        $this->assertStringContainsString(
            'plain',
            (string) $this->storedDocument($groupId),
            'the value reached the document rather than being normalized away to null'
        );

        $this->assertSame(
            ['plain'],
            $this->reloadStore()->getKeyValues($groupId, $keyConfig->getId())
        );
    }

    /**
     * Whether the stored entry of one key says that its value is a JSON envelope.
     */
    private function entryClaimsAnEnvelope(int $groupId, int $keyId): bool
    {
        $document = json_decode((string) $this->storedDocument($groupId), true);

        return (bool) ($document['k'][$keyId][0]['j'] ?? false);
    }

    /**
     * An `encryptedField` key on group A, with the delegate a value of it has to be built against.
     *
     * @return array{Classificationstore\KeyConfig, Input}
     */
    private function createEncryptedKey(string $name): array
    {
        $delegate = new Input();
        $delegate->setName($name);

        $definition = new EncryptedFieldDefinition();
        $definition->setDelegateDatatype('input');
        $definition->setDelegate($delegate);

        $encryptedKey = $this->createKey($name, true, $definition);
        $this->assignKey($this->groupA, $encryptedKey, 2);

        return [$encryptedKey, $delegate];
    }

    /**
     * A `multiValue` key on group A whose inner type is an `encryptedField`, with the delegate of
     * that inner type a value has to be built against.
     *
     * $innerDelegate is the type the encryption wraps, an `input` by default: a scalar type and a
     * structured one take different routes into the document, so both are exercised through this
     * one fixture.
     *
     * @return array{Classificationstore\KeyConfig, Data}
     */
    private function createEncryptedMultiValueKey(string $name, ?Data $innerDelegate = null): array
    {
        $delegate = $innerDelegate ?? new Input();
        $delegate->setName($name);

        $inner = new EncryptedFieldDefinition();
        $inner->setName($name);
        $inner->setDelegateDatatype($delegate->getFieldType());
        $inner->setDelegate($delegate);

        $definition = new MultiValueDefinition();
        $definition->setDelegateDatatype($inner->getFieldType());
        $definition->setDelegate($inner);

        $multiValueKey = $this->createKey($name, true, $definition);
        $this->assignKey($this->groupA, $multiValueKey, 3);

        return [$multiValueKey, $delegate];
    }

    /**
     * A `multiValue` key on group A whose inner type is another `multiValue`, which in turn wraps an
     * `encryptedField`. Nothing refuses the nesting - `multiValue` is an accepted delegate type and
     * the loader rebuilds the chain layer by layer - so the storage paths have to hold for it.
     *
     * @return array{Classificationstore\KeyConfig, Input}
     */
    private function createNestedEncryptedMultiValueKey(string $name): array
    {
        $delegate = new Input();
        $delegate->setName($name);

        $encrypted = new EncryptedFieldDefinition();
        $encrypted->setName($name);
        $encrypted->setDelegateDatatype('input');
        $encrypted->setDelegate($delegate);

        $innerWrapper = new MultiValueDefinition();
        $innerWrapper->setName($name);
        $innerWrapper->setDelegateDatatype($encrypted->getFieldType());
        $innerWrapper->setDelegate($encrypted);

        $definition = new MultiValueDefinition();
        $definition->setDelegateDatatype($innerWrapper->getFieldType());
        $definition->setDelegate($innerWrapper);

        $nestedKey = $this->createKey($name, true, $definition);
        $this->assignKey($this->groupA, $nestedKey, 5);

        return [$nestedKey, $delegate];
    }

    /**
     * An `encryptedField` key on group A whose delegate is a `multiValue` wrapping a `geopoint` -
     * the wrapper order of {@see self::createEncryptedMultiValueKey()} turned around. The key's own
     * type is `encryptedField`, so it holds one value rather than a list; the `multiValue` sits
     * between the encryption and the coordinates purely as the inner type it is.
     *
     * The inner wrapper is returned, because it is the definition the stored
     * {@see \Pimcore\Model\DataObject\Data\EncryptedField} carries.
     *
     * @return array{Classificationstore\KeyConfig, MultiValueDefinition}
     */
    private function createMultiValueDelegatedEncryptedKey(string $name): array
    {
        $coordinates = new Geopoint();
        $coordinates->setName($name);

        $innerWrapper = new MultiValueDefinition();
        $innerWrapper->setName($name);
        $innerWrapper->setDelegateDatatype($coordinates->getFieldType());
        $innerWrapper->setDelegate($coordinates);

        $definition = new EncryptedFieldDefinition();
        $definition->setDelegateDatatype($innerWrapper->getFieldType());
        $definition->setDelegate($innerWrapper);

        $encryptedKey = $this->createKey($name, true, $definition);
        $this->assignKey($this->groupA, $encryptedKey, 6);

        return [$encryptedKey, $innerWrapper];
    }

    private function storeSecret(Classificationstore\KeyConfig $key, Input $delegate, string $secret): void
    {
        $groupId = $this->groupA->getId();

        $this->saveStore(function (Classificationstore $store) use ($groupId, $key, $delegate, $secret): void {
            $store->setLocalizedKeyValue($groupId, $key->getId(), new EncryptedField($delegate, $secret));
        });
    }

    /**
     * 300 keys in 3 languages in one group, beside the group the fixture already populated.
     *
     * @return Classificationstore\KeyConfig[]
     */
    private function seedBulkKeys(): array
    {
        $keyConfigs = [];

        $store = $this->reloadStore();
        for ($index = 0; $index < self::BULK_KEY_COUNT; $index++) {
            $keyConfig = $this->createKey('doc_bulk_' . $index);
            $this->assignKey($this->groupB, $keyConfig, $index);
            $keyConfigs[] = $keyConfig;

            foreach (self::BULK_LANGUAGES as $language) {
                $store->setLocalizedKeyValue($this->groupB->getId(), $keyConfig->getId(), 'first', $language);
            }
        }
        $store->save();

        return $keyConfigs;
    }

    private function saveStore(callable $change, bool $withoutDirtyDetection = false): void
    {
        $store = $this->reloadStore();
        $change($store);

        if (!$withoutDirtyDetection) {
            $store->save();

            return;
        }

        DataObject::disableDirtyDetection();

        try {
            $store->save();
        } finally {
            DataObject::enableDirtyDetection();
        }
    }

    private function reloadStore(): Classificationstore
    {
        $this->object = Csstore::getById($this->object->getId(), ['force' => true]);

        return $this->object->getCsstore();
    }

    private function openSecondConnection(): Connection
    {
        return DriverManager::getConnection(Db::get()->getParams());
    }

    private function grabDocument(Connection $connection, int $groupId): ?string
    {
        $values = $connection->fetchOne(
            'SELECT `values` FROM `' . $this->getDocumentTableName() . '`'
            . ' WHERE `id` = ? AND `fieldname` = ? AND `groupId` = ?',
            [$this->object->getId(), self::FIELDNAME, $groupId]
        );

        return $values === false ? null : (string) $values;
    }

    private function storedDocument(int $groupId): ?string
    {
        return $this->grabDocument(Db::get(), $groupId);
    }

    private function storedCollectionId(int $groupId): ?int
    {
        $collectionId = Db::get()->fetchOne(
            'SELECT `collectionId` FROM `' . $this->getDocumentTableName() . '`'
            . ' WHERE `id` = ? AND `fieldname` = ? AND `groupId` = ?',
            [$this->object->getId(), self::FIELDNAME, $groupId]
        );

        return $collectionId === false || $collectionId === null ? null : (int) $collectionId;
    }

    /**
     * @return int[]
     */
    private function storedGroupIds(): array
    {
        return array_map('intval', Db::get()->fetchFirstColumn(
            'SELECT `groupId` FROM `' . $this->getDocumentTableName() . '`'
            . ' WHERE `id` = ? AND `fieldname` = ? ORDER BY `groupId`',
            [$this->object->getId(), self::FIELDNAME]
        ));
    }

    private function getDocumentTableName(): string
    {
        return 'object_classificationstore_doc_' . $this->object->getClass()->getId();
    }
}
