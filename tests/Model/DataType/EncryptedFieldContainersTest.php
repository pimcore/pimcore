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

namespace Pimcore\Tests\Model\DataType;

use Closure;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\Key;
use Pimcore;
use Pimcore\Bundle\CoreBundle\Command\RotateEncryptionKeyCommand;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Encryption\EncryptionKeyProvider;
use Pimcore\Encryption\KeyRotationSweeper;
use Pimcore\Encryption\PayloadRewriter;
use Pimcore\Encryption\SweepContainer;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Data\BlockElement;
use Pimcore\Model\DataObject\Data\EncryptedField as EncryptedValue;
use Pimcore\Model\Element\Recyclebin\Item as RecyclebinItem;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\Version;
use Pimcore\Model\Version\Adapter\VersionStorageAdapterInterface;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tool\Storage;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An encrypted field in every container that can hold one.
 *
 * Before this, core had a single encrypted-field fixture — one top-level field on
 * `unittest`, round-tripped by AbstractDataTypeTestCase::testEncrypted() — so five of the
 * six containers an encrypted value can live in were never written to by a test, and the
 * two different storage encodings they produce were pinned nowhere.
 *
 * That matters to anything that has to FIND ciphertext rather than read it through the
 * model: the four containers with generated setters store Defuse's raw binary, beginning
 * with the bytes DE F5 02 00, while Block and Classification Store store the same
 * ciphertext hex-encoded, beginning with the ASCII "def50200". A scan written for one
 * silently skips the other, and the two it skips are the two whose values are least
 * visible. These tests state both.
 */
class EncryptedFieldContainersTest extends ModelTestCase
{
    private const STORE_NAME = 'encryptedContainersStore';

    private const GROUP_NAME = 'encryptedContainersGroup';

    private const KEY_NAME = 'csEncryptedValue';

    /** Defuse's version header: four bytes raw, eight characters hex-encoded. */
    private const DEFUSE_HEADER_RAW = "\xDE\xF5\x02\x00";

    private const DEFUSE_HEADER_HEX = 'def50200';

    private int $storeId;

    private int $groupId;

    private int $keyId;

    protected function setUpTestClasses(): void
    {
        $store = Classificationstore\StoreConfig::getByName(self::STORE_NAME);
        if (!$store) {
            $store = new Classificationstore\StoreConfig();
            $store->setName(self::STORE_NAME);
            $store->save();
        }
        $this->storeId = $store->getId();

        $group = Classificationstore\GroupConfig::getByName(self::GROUP_NAME, $this->storeId);
        if (!$group) {
            $group = new Classificationstore\GroupConfig();
            $group->setStoreId($this->storeId);
            $group->setName(self::GROUP_NAME);
            $group->save();
        }
        $this->groupId = $group->getId();

        $key = Classificationstore\KeyConfig::getByName(self::KEY_NAME, $this->storeId);
        if (!$key) {
            $key = new Classificationstore\KeyConfig();
            $key->setStoreId($this->storeId);
            $key->setName(self::KEY_NAME);
            $key->setEnabled(true);
            $key->setType('encryptedField');

            // The delegate is spelled out, not left to `delegateDatatype` alone. A key
            // definition carrying only the datatype rebuilds as a wrapper whose delegate is
            // null — Service::getFieldDefinitionFromJson() turns a null delegate into an
            // empty blob — and the classification store marshaller then dies calling
            // getFieldtype() on null, at the first read of the value.
            $definition = new ClassDefinition\Data\EncryptedField();
            $definition->setName(self::KEY_NAME);
            $definition->setDelegateDatatype('input');
            $delegate = new ClassDefinition\Data\Input();
            $delegate->setName(self::KEY_NAME);
            $definition->setDelegate($delegate);

            $key->setDefinition(json_encode($definition));
            $key->save();
        }
        $this->keyId = $key->getId();

        if (!Classificationstore\KeyGroupRelation::getByGroupAndKeyId($this->groupId, $this->keyId)) {
            $relation = new Classificationstore\KeyGroupRelation();
            $relation->setGroupId($this->groupId);
            $relation->setKeyId($this->keyId);
            $relation->setSorter(1);
            $relation->save();
        }

        $this->tester->setupFieldcollection_EncryptedContainers();
        // The class before the brick: the brick names the class field it lives in and
        // Objectbrick\Definition::save() resolves it.
        $this->tester->setupPimcoreClass_EncryptedContainers(['storeId' => $this->storeId]);
        $this->tester->setupObjectbrick_EncryptedContainers();
    }

    private function makeObject(string $key, string $plain = 'plain-value'): DataObject\Concrete
    {
        /** @var DataObject\Concrete $object */
        $object = new DataObject\EncryptedContainers();
        $object->setParentId(1);
        $object->setKey($key);
        $object->setPublished(true);

        $delegate = $this->blockDelegate();

        // Four containers take a plain string: the generated setter wraps it.
        $object->setPlainEncrypted($plain);
        $object->setLocalizedEncrypted('localized-value', 'en');

        $items = new DataObject\Fieldcollection();
        $item = new DataObject\Fieldcollection\Data\EncryptedContainersFc();
        $item->setFcEncryptedValue('fieldcollection-value');
        $items->add($item);
        $object->setFcsEncrypted($items);

        $bricks = $object->getBricksEncrypted();
        $brick = new DataObject\Objectbrick\Data\EncryptedContainersBrick($object);
        $brick->setBrickEncryptedValue('brick-value');
        $bricks->setEncryptedContainersBrick($brick);
        $object->setBricksEncrypted($bricks);

        // Block and Classification Store do NOT wrap a string. A plain value reaches a
        // Block as a null element and is dropped entirely by the store, and both look
        // exactly like a successful save — so both are given the wrapper explicitly.
        $object->setBlockEncrypted([[
            'inBlockEncrypted' => new BlockElement(
                'inBlockEncrypted',
                'encryptedField',
                new EncryptedValue($delegate, 'block-value')
            ),
        ]]);

        $store = $object->getCsEncrypted();
        $store->setActiveGroups([$this->groupId => true]);
        $store->setLocalizedKeyValue(
            $this->groupId,
            $this->keyId,
            new EncryptedValue($this->csDelegate(), 'classificationstore-value'),
            'en'
        );
        $object->setCsEncrypted($store);

        $object->save();

        return $object;
    }

    private function blockDelegate(): ClassDefinition\Data
    {
        $class = ClassDefinition::getByName('encryptedContainers');
        /** @var ClassDefinition\Data\Block $block */
        $block = $class->getFieldDefinition('blockEncrypted');
        /** @var ClassDefinition\Data\EncryptedField $inner */
        $inner = $block->getFieldDefinition('inBlockEncrypted');

        return $inner->getDelegate();
    }

    private function csDelegate(?int $keyId = null): ClassDefinition\Data
    {
        $key = Classificationstore\KeyConfig::getById($keyId ?? $this->keyId);
        /** @var ClassDefinition\Data\EncryptedField $definition */
        $definition = Classificationstore\Service::getFieldDefinitionFromKeyConfig($key);

        return $definition->getDelegate();
    }

    /**
     * The getters do not agree on a shape: a plain object column hands back the
     * Data\EncryptedField wrapper, while a localized field hands back the decrypted value
     * itself. Both are "the value" as far as these tests are concerned.
     */
    private function plainOf(mixed $value): string
    {
        return $value instanceof EncryptedValue ? (string) $value->getPlain() : (string) $value;
    }

    public function testEveryContainerRoundTripsItsEncryptedValue(): void
    {
        $saved = $this->makeObject('round-trip');
        \Pimcore\Cache\RuntimeCache::clear();

        /** @var DataObject\Concrete $object */
        $object = DataObject::getById($saved->getId(), ['force' => true]);

        $this->assertSame('plain-value', $this->plainOf($object->getPlainEncrypted()));
        $this->assertSame('localized-value', $this->plainOf($object->getLocalizedEncrypted('en')));

        $block = $object->getBlockEncrypted();
        $this->assertSame('block-value', $this->plainOf($block[0]['inBlockEncrypted']->getData()));

        $this->assertSame(
            'fieldcollection-value',
            $this->plainOf($object->getFcsEncrypted()->get(0)->getFcEncryptedValue())
        );
        $this->assertSame(
            'brick-value',
            $this->plainOf($object->getBricksEncrypted()->getEncryptedContainersBrick()
                ->getBrickEncryptedValue())
        );
        $this->assertSame(
            'classificationstore-value',
            $this->plainOf($object->getCsEncrypted()
                ->getLocalizedKeyValue($this->groupId, $this->keyId, 'en'))
        );
    }

    /**
     * What a sweep over the database has to look for, per container. This is the contract a
     * key-rotation tool reads: find the ciphertext without going through the model.
     */
    public function testTheStoredFormIsCiphertextInTheEncodingItsContainerUses(): void
    {
        $object = $this->makeObject('stored-form');
        $classId = ClassDefinition::getByName('encryptedContainers')->getId();
        $db = Db::get();

        $rawBinary = [
            'plain object column' => $db->fetchOne(
                "SELECT plainEncrypted FROM object_store_{$classId} WHERE oo_id = ?",
                [$object->getId()]
            ),
            'localized field' => $db->fetchOne(
                "SELECT localizedEncrypted FROM object_localized_data_{$classId} WHERE ooo_id = ? AND language = 'en'",
                [$object->getId()]
            ),
            'field collection' => $db->fetchOne(
                "SELECT fcEncryptedValue FROM object_collection_EncryptedContainersFc_{$classId} WHERE id = ?",
                [$object->getId()]
            ),
            'object brick' => $db->fetchOne(
                "SELECT brickEncryptedValue FROM object_brick_store_EncryptedContainersBrick_{$classId} WHERE id = ?",
                [$object->getId()]
            ),
        ];
        foreach ($rawBinary as $container => $stored) {
            $this->assertIsString($stored, "$container stored nothing");
            $this->assertStringStartsWith(
                self::DEFUSE_HEADER_RAW,
                $stored,
                "$container must store Defuse's RAW BINARY header"
            );
            $this->assertStringNotContainsString('-value', $stored, "$container leaked its plaintext");
        }

        $hex = [
            'block' => $db->fetchOne(
                "SELECT blockEncrypted FROM object_store_{$classId} WHERE oo_id = ?",
                [$object->getId()]
            ),
            'classification store' => $db->fetchOne(
                "SELECT value FROM object_classificationstore_data_{$classId} WHERE id = ? AND keyId = ?",
                [$object->getId(), $this->keyId]
            ),
        ];
        foreach ($hex as $container => $stored) {
            $this->assertIsString($stored, "$container stored nothing");
            $this->assertStringContainsStringIgnoringCase(
                self::DEFUSE_HEADER_HEX,
                $stored,
                "$container must store Defuse's HEX header — a raw-binary scan does not find it"
            );
            $this->assertStringNotContainsString('-value', $stored, "$container leaked its plaintext");
        }
    }

    /**
     * Defuse is length preserving — aes-256-ctr with a constant 84-byte envelope — so a
     * ciphertext can be replaced in place with no length change. Anything that rewrites
     * ciphertext inside a serialized payload depends on this: the enclosing `s:LEN:` prefix
     * has to stay valid.
     */
    public function testCiphertextLengthDoesNotDependOnTheKey(): void
    {
        $object = $this->makeObject('length-stable');
        $classId = ClassDefinition::getByName('encryptedContainers')->getId();

        $stored = Db::get()->fetchOne(
            "SELECT plainEncrypted FROM object_store_{$classId} WHERE oo_id = ?",
            [$object->getId()]
        );

        $key = \Defuse\Crypto\Key::loadFromAsciiSafeString(
            Pimcore::getContainer()->getParameter('pimcore.encryption.secret')
        );
        $other = \Defuse\Crypto\Key::createNewRandomKey();

        $plain = \Defuse\Crypto\Crypto::decrypt($stored, $key, true);
        $underOtherKey = \Defuse\Crypto\Crypto::encrypt($plain, $other, true);

        $this->assertSame(
            strlen($stored),
            strlen($underOtherKey),
            'ciphertext length must not depend on which key wrote it'
        );
        $this->assertSame(
            $plain,
            \Defuse\Crypto\Crypto::decrypt($underOtherKey, $other, true)
        );
    }

    // ---- key rotation -------------------------------------------------------------------------

    private const SIX = [
        SweepContainer::Object,
        SweepContainer::LocalizedField,
        SweepContainer::FieldCollection,
        SweepContainer::ObjectBrick,
        SweepContainer::Block,
        SweepContainer::ClassificationStore,
    ];

    private string $old;

    private string $new;

    /** @var list<string> */
    private array $tmpFiles = [];

    /** @var list<string> */
    private array $usedKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->old = (string) Pimcore::getContainer()->getParameter('pimcore.encryption.secret');
        $this->new = Key::createNewRandomKey()->saveToAsciiSafeString();
    }

    // every test writes under its own keys, so what it leaves would be unreadable to the next one
    private function purge(): void
    {
        $this->ring(...array_unique([$this->new, $this->old, ...$this->usedKeys]));
        foreach ((new DataObject\EncryptedContainers\Listing())->load() as $leftover) {
            $leftover->delete();
        }
        foreach (Db::get()->fetchFirstColumn("SELECT id FROM versions WHERE ctype = 'object'") as $versionId) {
            Version::getById((int) $versionId)?->delete();
        }
        foreach ((new RecyclebinItem\Listing())->load() as $item) {
            $item->delete();
        }
    }

    protected function tearDown(): void
    {
        $this->purge();
        $this->provider()->resetNamespace(EncryptionKeyProvider::CORE_NAMESPACE);
        array_map('unlink', array_filter($this->tmpFiles, 'file_exists'));
        parent::tearDown();
    }

    private function provider(): EncryptionKeyProvider
    {
        return Pimcore::getContainer()->get(EncryptionKeyProvider::class);
    }

    private function ring(string ...$keys): void
    {
        $this->usedKeys = [...$this->usedKeys, ...$keys];
        $this->provider()->registerNamespace(EncryptionKeyProvider::CORE_NAMESPACE, array_values($keys));
        RuntimeCache::clear();
    }

    private function journal(): string
    {
        $path = sys_get_temp_dir() . '/rotation-' . bin2hex(random_bytes(4)) . '.journal';
        $this->tmpFiles[] = $path;

        return $path;
    }

    /**
     * @return array<string, string>
     */
    private function plains(int $id): array
    {
        RuntimeCache::clear();
        /** @var DataObject\Concrete $object */
        $object = DataObject::getById($id, ['force' => true]);

        return $this->plainsOf($object);
    }

    /**
     * Every container's plaintext off an object in hand: the one a version or a restored recycle bin
     * item carries as well as a stored one.
     *
     * @return array<string, string>
     */
    private function plainsOf(DataObject\Concrete $object): array
    {
        return [
            'plain' => $this->plainOf($object->getPlainEncrypted()),
            'localized' => $this->plainOf($object->getLocalizedEncrypted('en')),
            'block' => $this->plainOf($object->getBlockEncrypted()[0]['inBlockEncrypted']->getData()),
            'fieldcollection' => $this->plainOf($object->getFcsEncrypted()->get(0)->getFcEncryptedValue()),
            'brick' => $this->plainOf($object->getBricksEncrypted()->getEncryptedContainersBrick()->getBrickEncryptedValue()),
            'cs' => $this->plainOf($object->getCsEncrypted()->getLocalizedKeyValue($this->groupId, $this->keyId, 'en')),
        ];
    }

    private function expectedPlains(string $plain = 'plain-value'): array
    {
        return [
            'plain' => $plain,
            'localized' => 'localized-value',
            'block' => 'block-value',
            'fieldcollection' => 'fieldcollection-value',
            'brick' => 'brick-value',
            'cs' => 'classificationstore-value',
        ];
    }

    /**
     * @return array<string, string> the stored bytes of the six data containers
     */
    private function storedBytes(int $id): array
    {
        $classId = ClassDefinition::getByName('encryptedContainers')->getId();
        $db = Db::get();

        return [
            'plain' => (string) $db->fetchOne("SELECT plainEncrypted FROM object_store_{$classId} WHERE oo_id = ?", [$id]),
            'block' => (string) $db->fetchOne("SELECT blockEncrypted FROM object_store_{$classId} WHERE oo_id = ?", [$id]),
            'localized' => (string) $db->fetchOne("SELECT localizedEncrypted FROM object_localized_data_{$classId} WHERE ooo_id = ? AND language = 'en'", [$id]),
            'fieldcollection' => (string) $db->fetchOne("SELECT fcEncryptedValue FROM object_collection_EncryptedContainersFc_{$classId} WHERE id = ?", [$id]),
            'brick' => (string) $db->fetchOne("SELECT brickEncryptedValue FROM object_brick_store_EncryptedContainersBrick_{$classId} WHERE id = ?", [$id]),
            'cs' => (string) $db->fetchOne("SELECT value FROM object_classificationstore_data_{$classId} WHERE id = ? AND keyId = ?", [$id, $this->keyId]),
        ];
    }

    private function sweeper(?Closure $afterBatch = null, ?PayloadRewriter $rewriter = null): KeyRotationSweeper
    {
        $container = Pimcore::getContainer();

        return new class(Db::get(), $this->provider(), $rewriter ?? $container->get(PayloadRewriter::class), $container->get(VersionStorageAdapterInterface::class), $afterBatch) extends KeyRotationSweeper {
            public function __construct($db, $provider, $rewriter, $versions, private readonly ?Closure $hook)
            {
                parent::__construct($db, $provider, $rewriter, $versions);
            }

            protected function afterBatch(SweepContainer $container): void
            {
                if ($this->hook !== null) {
                    ($this->hook)($container);
                }
            }
        };
    }

    private function recycle(DataObject\AbstractObject $object): RecyclebinItem
    {
        RecyclebinItem::create($object);

        return RecyclebinItem::getById((int) Db::get()->fetchOne('SELECT MAX(id) FROM recyclebin'));
    }

    private function versionPayload(int $objectId): string
    {
        $id = (int) Db::get()->fetchOne("SELECT MAX(id) FROM versions WHERE cid = ? AND ctype = 'object'", [$objectId]);

        return (string) Pimcore::getContainer()->get(VersionStorageAdapterInterface::class)->loadMetaData(Version::getById($id));
    }

    private function sumOf(array $perContainer, array $containers = self::SIX): int
    {
        return array_sum(array_map(static fn (SweepContainer $c): int => $perContainer[$c->value], $containers));
    }

    public function testEveryValueWrittenUnderARetiredKeyStillReadsWhileItIsInTheRing(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('ring-reads');

        $this->ring($this->new, $this->old);

        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * The default instance: no data-key variable set anywhere. The ring the container hands out is the
     * instance secret alone, which is what makes this change invisible to an instance that configures
     * nothing.
     */
    public function testWithoutTheDataKeysVariableTheCoreRingIsTheInstanceSecretAlone(): void
    {
        $this->provider()->resetNamespace(EncryptionKeyProvider::CORE_NAMESPACE);
        $ring = $this->provider()->getRing();

        $this->assertCount(1, $ring);
        $this->assertSame($this->old, $ring[0]->getKey()->saveToAsciiSafeString());
        $this->assertSame($ring[0]->getId(), $this->provider()->getCurrentKey()->getId());

        // and a value still round-trips with nothing registered at all
        $object = $this->makeObject('default-ring');
        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    public function testASaveUnderARingOfTwoIsStoredUnderTheNewKeyOnly(): void
    {
        $this->ring($this->new, $this->old);
        $object = $this->makeObject('written-under-new');

        $this->assertStoredUnderTheNewKeyAlone($object->getId());
    }

    /**
     * Every stored value of the six containers reads under the new key and under no other. Asserted
     * both of a fresh save under a ring of two and of what a sweep left behind, because they are the
     * same claim about the same bytes.
     */
    private function assertStoredUnderTheNewKeyAlone(int $id): void
    {
        foreach ($this->storedBytes($id) as $container => $stored) {
            // the stored plaintext is the delegate's resource form; for the inputs here it is the string itself
            $hex = in_array($container, ['block', 'cs'], true);
            if ($hex) {
                preg_match('/' . self::DEFUSE_HEADER_HEX . '[0-9a-f]+/', $stored, $m);
                $stored = (string) $m[0];
            }
            $this->assertSame(
                $this->expectedPlains()[$container],
                Crypto::decrypt($stored, Key::loadFromAsciiSafeString($this->new), !$hex),
                $container
            );

            try {
                Crypto::decrypt($stored, Key::loadFromAsciiSafeString($this->old), !$hex);
                $this->fail($container . ' must not decrypt with the old key');
            } catch (CryptoException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testASweepRewritesAllSixContainersAndTheyReadUnderTheNewKeyAlone(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('sweep-six');
        $id = $object->getId();
        // recycled, not deleted: the recyclebin row is what makes the date assertion below bite
        $this->recycle($object);
        $before = $this->storedBytes($id);
        $modified = Db::get()->fetchOne('SELECT modificationDate FROM objects WHERE id = ?', [$id]);
        $versions = Db::get()->fetchOne('SELECT COUNT(*) FROM versions');
        $recycle = Db::get()->fetchAllAssociative('SELECT id, date FROM recyclebin');
        $this->assertNotSame([], $recycle);

        $this->ring($this->new, $this->old);
        $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();
        $oldId = $report['retired_key_ids'][0];

        $this->assertSame(6, $this->sumOf($report['rewritten']));
        $this->assertSame(1, $report['rewritten']['block']);
        $this->assertSame(1, $report['rewritten']['classificationstore']);
        $this->assertSame($modified, Db::get()->fetchOne('SELECT modificationDate FROM objects WHERE id = ?', [$id]));
        $this->assertSame($versions, Db::get()->fetchOne('SELECT COUNT(*) FROM versions'));
        $this->assertSame($recycle, Db::get()->fetchAllAssociative('SELECT id, date FROM recyclebin'));
        $this->assertNotSame($before, $this->storedBytes($id));

        // the retirement answer: every container, not the six data ones alone
        $this->assertSame(
            array_fill_keys(array_map(static fn (SweepContainer $c): string => $c->value, SweepContainer::cases()), 0),
            $report['requires_key'][$oldId],
            'after a clean sweep nothing in any container still needs the retired key'
        );

        $this->assertStoredUnderTheNewKeyAlone($id);

        $this->ring($this->new);
        $this->assertSame($this->expectedPlains(), $this->plains($id));
    }

    public function testAVersionSweptUnderANewKeyKeepsItsLengthAndReadsUnderItAlone(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('sweep-version');
        $length = strlen($this->versionPayload($object->getId()));
        $this->assertStringContainsString(PayloadRewriter::MARKER, $this->versionPayload($object->getId()));

        $this->ring($this->new, $this->old);
        $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();

        $this->assertGreaterThanOrEqual(1, $report['rewritten']['version']);
        $this->assertSame($length, strlen($this->versionPayload($object->getId())));

        $this->ring($this->new);
        $id = (int) Db::get()->fetchOne("SELECT MAX(id) FROM versions WHERE cid = ? AND ctype = 'object'", [$object->getId()]);
        $data = Version::getById($id)->getData();

        // every plaintext the payload carries, not one of the six: a rewriter that stopped matching
        // five of the slots reports them as already current, never as skipped
        $this->assertInstanceOf(DataObject\Concrete::class, $data);
        $this->assertSame($this->expectedPlains(), $this->plainsOf($data));
    }

    public function testARecycleBinItemIsSweptByTheSameRewriterAndRestores(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('sweep-recycle');
        $id = $object->getId();
        $item = $this->recycle($object);
        $file = $item->getStorageFile();
        $storage = Storage::get('recycle_bin');
        $length = strlen($storage->read($file));
        $object->delete();

        // a second item holding no encrypted field: its payload carries no marker and must be left alone
        $plain = new DataObject\Folder();
        $plain->setParentId(1);
        $plain->setKey('recycle-without-encryption');
        $plain->save();
        $plainFile = $this->recycle($plain)->getStorageFile();
        $plainBefore = $storage->read($plainFile);
        $plain->delete();

        $this->ring($this->new, $this->old);
        $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();

        $this->assertSame(1, $report['rewritten']['recyclebin']);
        $this->assertSame($length, strlen($storage->read($file)));
        $this->assertSame($plainBefore, $storage->read($plainFile), 'a payload with no marker must be byte-identical');
        // the six-container field count is the data tables' alone
        $this->assertSame(0, $this->sumOf($report['rewritten']));

        $this->ring($this->new);
        RecyclebinItem::getById($item->getId())->restore();
        $this->assertSame($this->expectedPlains(), $this->plains($id));
    }

    public function testAPayloadWhoseSlotDoesNotReadBackIsLeftIdenticalAndTheCommandExitsNonZero(): void
    {
        $this->ring($this->old);
        $first = $this->makeObject('payload-a', 'plain-a');
        $second = $this->makeObject('payload-b', 'plain-poison');
        $third = $this->makeObject('payload-c', 'plain-c');
        $untouched = $this->versionPayload($second->getId());

        $this->ring($this->new, $this->old);
        $rewriter = new class($this->provider()) extends PayloadRewriter {
            protected function encryptUnderCurrentKey(string $plain, bool $rawBinary, string $namespace): string
            {
                return parent::encryptUnderCurrentKey(
                    str_contains($plain, 'plain-poison') ? str_repeat('x', strlen($plain)) : $plain,
                    $rawBinary,
                    $namespace
                );
            }
        };
        $journal = $this->journal();
        $command = new RotateEncryptionKeyCommand($this->sweeper(null, $rewriter), $this->provider());
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--journal' => $journal, '--json' => true]);

        $this->assertNotSame(0, $exit);
        $this->assertSame($untouched, $this->versionPayload($second->getId()));
        $this->assertStringContainsString('"version', $tester->getDisplay());
        $this->assertStringContainsString('does not decrypt back', $tester->getDisplay());
        $this->assertStringContainsString('failed', (string) file_get_contents($journal));
        $this->assertStringNotContainsString(PayloadRewriter::MARKER . 'x', $this->versionPayload($first->getId()));

        $this->ring($this->new);
        $this->assertSame('plain-a', $this->plains($first->getId())['plain']);
        $this->assertSame('plain-c', $this->plains($third->getId())['plain']);
    }

    /**
     * The same read-back check over the other payload container, so that "one rewriter serves both" is
     * pinned rather than asserted of versions alone.
     */
    public function testACorruptRecycleBinPayloadIsLeftIdenticalWhileTheOthersAreRewritten(): void
    {
        $this->ring($this->old);
        $storage = Storage::get('recycle_bin');
        $files = [];
        foreach (['plain-a', 'plain-poison', 'plain-c'] as $plain) {
            $object = $this->makeObject('recycle-' . $plain, $plain);
            $files[$plain] = $this->recycle($object)->getStorageFile();
            // deleted, so the only thing left carrying the marker is the recycle bin payload
            $object->delete();
        }
        $before = array_map(static fn (string $file): string => $storage->read($file), $files);

        $this->ring($this->new, $this->old);
        $journal = $this->journal();
        $command = new RotateEncryptionKeyCommand($this->sweeper(null, $this->poisoningRewriter()), $this->provider());
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--journal' => $journal, '--json' => true]);

        $this->assertNotSame(0, $exit);
        $this->assertSame($before['plain-poison'], $storage->read($files['plain-poison']));
        $this->assertNotSame($before['plain-a'], $storage->read($files['plain-a']));
        $this->assertNotSame($before['plain-c'], $storage->read($files['plain-c']));
        $summary = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $summary['rewritten']['recyclebin']);
        $this->assertSame(1, $summary['left_with_older_key']['recyclebin']);
        // the failing payload is named by its own storage file, in the output and in the journal
        $this->assertStringContainsString(basename($files['plain-poison']), $tester->getDisplay());
        $this->assertStringContainsString('does not decrypt back', $tester->getDisplay());
        $this->assertStringContainsString('recyclebin', (string) file_get_contents($journal));
    }

    private function poisoningRewriter(): PayloadRewriter
    {
        return new class($this->provider()) extends PayloadRewriter {
            protected function encryptUnderCurrentKey(string $plain, bool $rawBinary, string $namespace): string
            {
                return parent::encryptUnderCurrentKey(
                    str_contains($plain, 'plain-poison') ? str_repeat('x', strlen($plain)) : $plain,
                    $rawBinary,
                    $namespace
                );
            }
        };
    }

    public function testSweepingWithoutPayloadsLeavesThemAndReportsHowManyWereLeft(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('skip-payloads');
        $item = $this->recycle($object);
        $version = $this->versionPayload($object->getId());
        $recycle = Storage::get('recycle_bin')->read($item->getStorageFile());

        $this->ring($this->new, $this->old);
        $report = $this->sweeper()->sweep(skipPayloads: true, journalPath: $this->journal())->toArray();
        $oldId = $report['retired_key_ids'][0];

        $this->assertSame($version, $this->versionPayload($object->getId()));
        $this->assertSame($recycle, Storage::get('recycle_bin')->read($item->getStorageFile()));
        $this->assertGreaterThanOrEqual(1, $report['left_with_older_key']['version']);
        $this->assertGreaterThanOrEqual(1, $report['left_with_older_key']['recyclebin']);
        $this->assertSame(6, $this->sumOf($report['rewritten']));
        $this->assertSame(0, $this->sumOf($report['requires_key'][$oldId]));
        $this->assertGreaterThanOrEqual(1, $report['requires_key'][$oldId]['version']);
        $this->assertGreaterThanOrEqual(1, $report['requires_key'][$oldId]['recyclebin']);
    }

    public function testASweepInterruptedAfterABatchIsFinishedByRunningItAgain(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('interrupted');

        $this->ring($this->new, $this->old);
        $seen = 0;

        try {
            $this->sweeper(function () use (&$seen): void {
                if (++$seen === 1) {
                    throw new RuntimeException('stop after the first batch');
                }
            })->sweep(batchSize: 1, journalPath: $this->journal());
            $this->fail('the hook must stop the sweep');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));

        $this->sweeper()->sweep(batchSize: 1, journalPath: $this->journal());
        $stored = $this->storedBytes($object->getId());
        $again = $this->sweeper()->sweep(batchSize: 1, journalPath: $this->journal())->toArray();

        $this->assertSame(0, $this->sumOf($again['rewritten']));
        $this->assertSame(0, $again['rewritten']['version']);
        $this->assertSame(1, $again['already_current']['block']);
        $this->assertSame($stored, $this->storedBytes($object->getId()));
    }

    public function testADryRunWritesNothingAndReportsTheInstanceCounts(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('dry-run');
        $before = $this->storedBytes($object->getId());
        $version = $this->versionPayload($object->getId());
        $recycleFile = $this->recycle($object)->getStorageFile();
        $recycle = Storage::get('recycle_bin')->read($recycleFile);
        $journal = $this->journal();

        $this->ring($this->new, $this->old);
        $report = $this->sweeper()->sweep(dryRun: true, journalPath: $journal)->toArray();

        $this->assertFileDoesNotExist($journal);
        $this->assertSame($before, $this->storedBytes($object->getId()));
        $this->assertSame($version, $this->versionPayload($object->getId()));
        $this->assertSame($recycle, Storage::get('recycle_bin')->read($recycleFile));
        $this->assertSame(0, $this->sumOf($report['rewritten'], SweepContainer::cases()));
        $this->assertGreaterThanOrEqual(6, $this->sumOf($report['definitions']));
        $this->assertGreaterThanOrEqual(6, $this->sumOf($report['values']));
        $this->assertGreaterThanOrEqual(1, $report['values']['version']);
        $this->assertGreaterThanOrEqual(1, $report['values']['recyclebin']);
        // the dependency report is what the dry run is read for: both payload containers still need the old key
        $this->assertGreaterThanOrEqual(1, $report['requires_key'][$report['retired_key_ids'][0]]['recyclebin']);
    }

    /**
     * A class field saved straight from PHP objects persists `delegate => NULL` — the import path is the
     * only thing that wires a delegate — so this is the shape a real instance carries, not an invented one.
     */
    private function classWithANullDelegateField(string $name): ClassDefinition
    {
        $field = new ClassDefinition\Data\EncryptedField();
        $field->setName('nullDelegateEncrypted');
        $field->setDelegateDatatype('input');

        $layout = new Panel('root');
        $layout->addChild($field);

        $class = new ClassDefinition();
        $class->setName($name);
        $class->setLayoutDefinitions($layout);
        $class->save();

        $this->assertNull($class->getFieldDefinition('nullDelegateEncrypted')->getDelegate());

        return $class;
    }

    public function testADefinitionWithoutADelegateIsSkippedAndCountedWhileTheRestIsRewritten(): void
    {
        $this->ring($this->old);
        // other suites leave classes behind whose encrypted fields carry no delegate; the sweep skips and
        // counts those too, so what this test made is the difference to what was there before it
        $baseline = $this->sweeper()->sweep(dryRun: true)->toArray()['skipped_count'];
        $object = $this->makeObject('malformed');
        $nullDelegate = $this->classWithANullDelegateField('encryptedNullDelegate');
        $broken = new Classificationstore\KeyConfig();
        $broken->setStoreId($this->storeId);
        $broken->setName('csBroken');
        $broken->setEnabled(true);
        $broken->setType('encryptedField');
        $definition = new ClassDefinition\Data\EncryptedField();
        $definition->setName('csBroken');
        $definition->setDelegateDatatype('input');
        $delegate = new ClassDefinition\Data\Input();
        $delegate->setName('csBroken');
        $definition->setDelegate($delegate);
        $broken->setDefinition(json_encode($definition));
        $broken->save();

        $relation = new Classificationstore\KeyGroupRelation();
        $relation->setGroupId($this->groupId);
        $relation->setKeyId($broken->getId());
        $relation->setSorter(2);
        $relation->save();

        // a value written while the definition was still healthy: this is what goes on needing the old key
        $store = $object->getCsEncrypted();
        $store->setLocalizedKeyValue(
            $this->groupId,
            $broken->getId(),
            new EncryptedValue($this->csDelegate($broken->getId()), 'broken-key-value'),
            'en'
        );
        $object->setCsEncrypted($store);
        $object->save();

        Db::get()->executeStatement("UPDATE classificationstore_keys SET definition = JSON_REMOVE(definition, '$.delegate') WHERE id = ?", [$broken->getId()]);
        $storedBefore = json_decode((string) Db::get()->fetchOne('SELECT definition FROM classificationstore_keys WHERE id = ?', [$broken->getId()]), true);
        $this->assertArrayNotHasKey('delegate', $storedBefore);
        $classId = ClassDefinition::getByName('encryptedContainers')->getId();

        try {
            $this->ring($this->new, $this->old);
            $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();
        } finally {
            // the row goes before the key, so nothing later reads a value whose key config is gone
            Db::get()->executeStatement(
                sprintf('DELETE FROM object_classificationstore_data_%s WHERE keyId = ?', $classId),
                [$broken->getId()]
            );
            $relation->delete();
            $broken->delete();
            $nullDelegate->delete();
        }

        $oldId = $report['retired_key_ids'][0];

        // two malformed definitions, each skipped, counted and named: the class field and the store key
        $this->assertSame(
            2,
            $this->sumOf($report['skipped_count'], SweepContainer::cases()) - $this->sumOf($baseline, SweepContainer::cases())
        );
        $this->assertSame(1, $report['skipped_count']['classificationstore'] - ($baseline['classificationstore'] ?? 0));
        $this->assertSame(1, $report['skipped_count']['object'] - ($baseline['object'] ?? 0));
        $this->assertStringContainsString('csBroken', json_encode($report['skipped']));
        $this->assertStringContainsString('nullDelegateEncrypted', json_encode($report['skipped']));

        $this->assertSame(6, $this->sumOf($report['rewritten']));
        $this->assertSame([], $report['failed']);
        // and the value under the skipped definition is still counted against the retired key
        $this->assertGreaterThanOrEqual(1, $report['requires_key'][$oldId]['classificationstore']);

        $this->ring($this->new);
        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * Two `objectbricks` fields of one class that both allow the same brick reach that brick's encrypted
     * field twice, each with its own `seen`, while deduplicate() collapses the two identical targets into
     * the one column it is. `definitions` counts DEFINITIONS - two encrypted fields in one block are
     * still two - so one definition reached twice has to stay one.
     */
    public function testABrickAllowedByTwoFieldsOfOneClassCountsItsDefinitionOnce(): void
    {
        $this->ring($this->old);
        $before = $this->sweeper()->sweep(dryRun: true)->toArray();

        $layout = new Panel('root');
        foreach (['bricksOne', 'bricksTwo'] as $fieldName) {
            $field = new ClassDefinition\Data\Objectbricks();
            $field->setName($fieldName);
            $field->setAllowedTypes(['EncryptedContainersBrick']);
            $layout->addChild($field);
        }
        $class = new ClassDefinition();
        $class->setName('encryptedBrickTwice');
        $class->setLayoutDefinitions($layout);
        $class->save();

        try {
            $after = $this->sweeper()->sweep(dryRun: true)->toArray();
        } finally {
            $class->delete();
        }

        $this->assertSame(
            $before['definitions']['objectbrick'] + 1,
            $after['definitions']['objectbrick'],
            'the brick holds one encrypted field, however many fields of the class allow the brick'
        );
    }

    /**
     * A column missing from a table that EXISTS is a container the sweep could not read, and
     * `requires_key` reading zero for it is the number the retired key is dropped on. A table this
     * instance does not have stays silent - both classification store engines' tables are named for
     * every class that declares a store and only one of them is ever created.
     */
    public function testAColumnMissingFromATableThatExistsIsReportedRatherThanCountedAsZero(): void
    {
        $this->ring($this->old);

        $field = new ClassDefinition\Data\EncryptedField();
        $field->setName('goneEncrypted');
        $field->setDelegateDatatype('input');
        $layout = new Panel('root');
        $layout->addChild($field);

        $class = new ClassDefinition();
        $class->setName('encryptedColumnGone');
        $class->setLayoutDefinitions($layout);
        $class->save();
        $table = 'object_store_' . $class->getId();

        try {
            // the schema an instance carries when a class definition changed and no schema update has
            // run since, which is the shape a document table written before `checksum` existed has too
            Db::get()->executeStatement(sprintf('ALTER TABLE %s DROP COLUMN goneEncrypted', $table));
            $report = $this->sweeper()->sweep(dryRun: true)->toArray();
        } finally {
            $class->delete();
        }

        $missing = array_values(array_filter(
            $report['skipped'],
            static fn (array $skip): bool => str_contains($skip['reason'], 'no such column')
                && $skip['name'] === $table . '.goneEncrypted'
        ));

        $this->assertCount(1, $missing);
        $this->assertSame($table . '.goneEncrypted', $missing[0]['name']);
        $this->assertSame('object', $missing[0]['container']);
    }

    /**
     * The same answer one level up, where the whole class is what could not be read.
     *
     * `(new ClassDefinition\Listing())->load()` returns the classes that BUILD and drops the rest -
     * its Dao keeps only the truthy models and ClassDefinition::getById() logs at info and answers null
     * for a row of `classes` whose `var/classes` file is missing or unbuildable. So that class was
     * never walked, never skipped and never counted: every one of its containers reported zero values
     * requiring the retired key while the ciphertext sat untouched, and that zero is the number the key
     * is dropped on. A console container without the `var/classes` volume and a deploy that regenerates
     * it and misses a file are both this state.
     */
    public function testAClassTheListingCouldNotBuildIsReportedRatherThanCountedAsZero(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('definition-aside');
        $before = $this->storedBytes($object->getId());
        $file = ClassDefinition::getByName('encryptedContainers')->getDefinitionFile();
        $aside = $file . '.aside';

        $this->ring($this->new, $this->old);
        $this->assertTrue(rename($file, $aside), 'the definition file has to be moved aside');
        $tester = new CommandTester(new RotateEncryptionKeyCommand($this->sweeper(), $this->provider()));

        try {
            // the definition file cache invalidates itself on the file's mtime; the runtime cache,
            // which the Listing's Dao reads first, is cleared here
            RuntimeCache::clear();
            $exit = $tester->execute(['--journal' => $this->journal(), '--json' => true]);
        } finally {
            rename($aside, $file);
            RuntimeCache::clear();
        }

        $summary = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $oldId = $summary['retired_key_ids'][0];

        $this->assertNotSame(0, $exit, 'a run whose discovery was incomplete must not exit 0');
        $this->assertFalse($summary['discovery_complete']);
        $this->assertSame($before, $this->storedBytes($object->getId()), 'no value of that class was read or written');

        // every table of it this instance HAS is named, cross-checked against information_schema
        $unscanned = implode(' ', array_column($summary['unscanned'], 'name'));
        foreach (['object_store_', 'object_localized_data_', 'object_collection_', 'object_brick_store_', 'object_classificationstore_'] as $table) {
            $this->assertStringContainsString($table, $unscanned);
        }
        $this->assertStringContainsString('could not be built', (string) json_encode($summary['unscanned']));

        // and the one thing it must not answer with: a container nobody looked at has no count
        foreach (self::SIX as $container) {
            $this->assertNull($summary['requires_key'][$oldId][$container->value], $container->value);
        }

        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * The second site of that shape: FieldcollectionDefinition::getByKey() and
     * ObjectbrickDefinition::getByKey() answer null when the definition file is not there, which the
     * walk passed over in silence - a deploy that regenerates `var/classes` and misses one brick is the
     * ordinary way into it. The class itself still builds, so only that container is unanswered and the
     * other five are swept as usual.
     */
    public function testABrickDefinitionThatCouldNotBeBuiltIsReportedRatherThanCountedAsZero(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('brick-aside');
        $before = $this->storedBytes($object->getId());
        $file = DataObject\Objectbrick\Definition::getByKey('EncryptedContainersBrick')->getDefinitionFile();
        $aside = $file . '.aside';

        $this->ring($this->new, $this->old);
        $this->assertTrue(rename($file, $aside), 'the brick definition file has to be moved aside');

        try {
            RuntimeCache::clear();
            $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();
        } finally {
            rename($aside, $file);
            RuntimeCache::clear();
        }

        $oldId = $report['retired_key_ids'][0];
        $after = $this->storedBytes($object->getId());

        $this->assertFalse($report['discovery_complete']);
        $this->assertStringContainsString(
            'object_brick_store_EncryptedContainersBrick_',
            implode(' ', array_column($report['unscanned'], 'name'))
        );
        $this->assertNull($report['requires_key'][$oldId]['objectbrick']);
        $this->assertSame($before['brick'], $after['brick'], 'the brick value was never read');

        // the class builds, so the other five containers are swept and answer with a number
        $this->assertSame(5, $this->sumOf($report['rewritten']));
        $this->assertSame(0, $report['requires_key'][$oldId]['object']);
        $this->assertNotSame($before['plain'], $after['plain']);

        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * The same deploy, in the state it actually leaves - and the one the test above cannot reach.
     *
     * A class is hydrated through its setters, and {@see ClassDefinition\Data\Objectbricks::setAllowedTypes()}
     * DROPS every type whose `Definition::getByKey()` is falsy, with a `Logger::warn` and nothing else,
     * before anything reads the list. So once the class is hydrated after the brick file is gone,
     * `getAllowedTypes()` no longer names the brick, `getByKey()` is never called, and the null-definition
     * branch the test above pins is unreachable: the brick's rows go unread while `objectbrick` reports a
     * clean zero. That test passes because the class object it sweeps with was hydrated while the brick
     * file was still there - {@see ClassDefinition\DefinitionFileCache} keys on the CLASS file's mtime,
     * which moving the brick file does not touch - so it pins the other half of the shape, a definition
     * that is listed and cannot be built.
     *
     * What answers for this half is the cross-check against `information_schema`: the brick's table
     * exists, its class-id suffix names a class the walk did read, and that class declares its key
     * nowhere, so it is a container nobody looked at - named with its table, counted for nothing, and the
     * run fails.
     */
    public function testABrickDroppedFromAllowedTypesBeforeTheClassWasHydratedIsNamedWithItsTable(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('brick-dropped-from-allowed-types');
        $before = $this->storedBytes($object->getId());
        $classId = ClassDefinition::getByName('encryptedContainers')->getId();
        $file = DataObject\Objectbrick\Definition::getByKey('EncryptedContainersBrick')->getDefinitionFile();
        $aside = $file . '.aside';

        $this->ring($this->new, $this->old);
        $this->assertTrue(rename($file, $aside), 'the brick definition file has to be moved aside');
        $tester = new CommandTester(new RotateEncryptionKeyCommand($this->sweeper(), $this->provider()));

        try {
            // both caches, so the class is hydrated from its file with the brick file already gone:
            // clearing the runtime cache alone hands back the definition object that was built while
            // the brick was there, which is the one state this cannot be tested in
            RuntimeCache::clear();
            ClassDefinition\DefinitionFileCache::clear();

            $this->assertNotContains(
                'EncryptedContainersBrick',
                ClassDefinition::getByName('encryptedContainers')->getFieldDefinition('bricksEncrypted')->getAllowedTypes(),
                'core has to have dropped the brick from allowedTypes for this to be the state under test'
            );

            $exit = $tester->execute(['--journal' => $this->journal(), '--json' => true]);
        } finally {
            rename($aside, $file);
            RuntimeCache::clear();
            ClassDefinition\DefinitionFileCache::clear();
        }

        $summary = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $oldId = $summary['retired_key_ids'][0];
        $after = $this->storedBytes($object->getId());

        $this->assertNotSame(0, $exit, 'a container nobody looked at must not exit 0');
        $this->assertFalse($summary['discovery_complete']);
        $this->assertStringContainsString(
            'object_brick_store_EncryptedContainersBrick_' . $classId,
            implode(' ', array_column($summary['unscanned'], 'name')),
            'the table itself has to be named, not just the brick'
        );
        $this->assertNull($summary['requires_key'][$oldId]['objectbrick']);
        $this->assertSame($before['brick'], $after['brick'], 'the brick value was never read');

        // the class itself builds, so what the walk DID reach is swept and answers with a number
        $this->assertSame(0, $summary['requires_key'][$oldId]['object']);
        $this->assertNotSame($before['plain'], $after['plain']);

        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * The hole beside it, and the advisory it owes the operator.
     *
     * A container table whose class-id suffix matches no row of `classes` is not a gap in discovery: the
     * class is gone, so the application will never read those rows again. But the retired key still
     * reads the ciphertext in them, and this report is where the decision to drop that key is taken, so
     * the table is named and counted while the exit code is left alone.
     */
    public function testAContainerTableWhoseClassIsGoneIsNamedWithoutFailingTheRun(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('table-without-a-class');
        $classId = ClassDefinition::getByName('encryptedContainers')->getId();
        $db = Db::get();
        // lower cased throughout: the server lower cases a table name under `lower_case_table_names`,
        // and this one is asserted on by name
        $orphan = 'object_brick_store_ghostbrick_gone' . bin2hex(random_bytes(4));
        $db->executeStatement(sprintf('CREATE TABLE %s LIKE object_brick_store_EncryptedContainersBrick_%s', $orphan, $classId));

        $this->ring($this->new, $this->old);
        $tester = new CommandTester(new RotateEncryptionKeyCommand($this->sweeper(), $this->provider()));

        try {
            $exit = $tester->execute(['--journal' => $this->journal()]);
        } finally {
            $db->executeStatement('DROP TABLE ' . $orphan);
        }

        $display = $tester->getDisplay();

        $this->assertSame(0, $exit, 'a table whose class is gone is advisory and must not fail the run');
        // one table reads as one table: the line is counted, so it is also pluralised
        $this->assertStringContainsString('1 table matched no class and was not scanned', $display);
        $this->assertStringContainsString($orphan, $display, 'the operator decides on it, so it is named');
        // and the counts the retirement decision is taken on are still answered, not blanked
        $this->assertStringContainsString('"objectbrick":0', $display);

        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * The same advisory, for a class that is gone from `classes` altogether.
     *
     * An orphan `object_store_<id>` reaches this state by the one route an orphan brick table reaches
     * it by - {@see \Pimcore\Model\DataObject\ClassDefinition\Dao::delete()} drops the object tables,
     * the brick tables and the collection tables together, so neither survives a clean delete - and it
     * holds ciphertext a retired key reads just as readily. It went unmentioned while the brick table
     * beside it was named, because the orphan pass read a brick-and-collection prefix list rather than
     * the whole container family {@see KeyRotationSweeper::containerTablePatterns()}.
     */
    public function testAnObjectStoreTableWhoseClassIsGoneIsNamedWithoutFailingTheRun(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('object-store-without-a-class');
        $classId = ClassDefinition::getByName('encryptedContainers')->getId();
        $db = Db::get();
        // lower cased and asserted on by name, for the reason the brick case above gives
        $orphan = 'object_store_gone' . bin2hex(random_bytes(4));
        $db->executeStatement(sprintf('CREATE TABLE %s LIKE object_store_%s', $orphan, $classId));

        $this->ring($this->new, $this->old);
        $tester = new CommandTester(new RotateEncryptionKeyCommand($this->sweeper(), $this->provider()));

        try {
            $exit = $tester->execute(['--journal' => $this->journal(), '--json' => true]);
        } finally {
            $db->executeStatement('DROP TABLE ' . $orphan);
        }

        $summary = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit, 'a table whose class is gone is advisory and must not fail the run');
        $this->assertTrue(
            $summary['discovery_complete'],
            'nothing the walk expected to read is missing: the class itself is gone'
        );
        $this->assertContains($orphan, $summary['tables_without_class']);
        // and the counts the retirement decision is taken on are still answered, not blanked
        $this->assertSame(0, $summary['requires_key'][$summary['retired_key_ids'][0]]['object']);

        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * `left_with_older_key` answers for every container, not for payloads alone. It used to be added in
     * sweepPayload() only, so one dry run reported a non-zero `left` for versions and recyclebin and 0
     * for all six column containers in the identical situation - while `requires_key` named the very
     * same values beside it.
     */
    public function testADryRunReportsEveryValueItWouldLeaveWithTheRetiredKey(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('left-per-container');
        $this->recycle($object);

        $this->ring($this->new, $this->old);
        $dry = $this->sweeper()->sweep(dryRun: true)->toArray();
        $oldId = $dry['retired_key_ids'][0];

        $this->assertSame(6, $this->sumOf($dry['left_with_older_key']));
        $this->assertGreaterThanOrEqual(1, $dry['left_with_older_key']['version']);
        $this->assertGreaterThanOrEqual(1, $dry['left_with_older_key']['recyclebin']);

        // the two columns say the same thing about the six: what a value still requires is what it is
        // left with when the run writes nothing
        foreach (self::SIX as $container) {
            $this->assertSame(
                $dry['requires_key'][$oldId][$container->value],
                $dry['left_with_older_key'][$container->value],
                $container->value
            );
        }

        $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();

        $this->assertSame(6, $this->sumOf($report['rewritten']));
        $this->assertSame(0, $this->sumOf($report['left_with_older_key']), 'a run that rewrote them leaves nothing');
        $this->assertSame(0, $report['left_with_older_key']['recyclebin']);

        $this->ring($this->new);
        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    public function testEachRunAppendsOneJournalEntry(): void
    {
        $this->ring($this->old);
        $this->makeObject('journal');
        $journal = $this->journal();

        $this->ring($this->new, $this->old);
        $this->sweeper()->sweep(journalPath: $journal);
        $first = file($journal, FILE_IGNORE_NEW_LINES);
        $this->sweeper()->sweep(journalPath: $journal);
        $lines = file($journal, FILE_IGNORE_NEW_LINES);

        $this->assertCount(2, $lines);
        $this->assertSame($first[0], $lines[0]);
        $entry = json_decode($lines[1], true);
        $this->assertNotFalse(strtotime($entry['date']));
        $this->assertCount(1, $entry['current_key_ids']);
        $this->assertCount(1, $entry['retired_key_ids']);
        $this->assertCount(8, $entry['rewritten']);
        $this->assertCount(8, $entry['skipped']);
        $this->assertArrayHasKey('from', $entry['exposure_window']);
        $this->assertArrayHasKey('to', $entry['exposure_window']);
    }

    /**
     * The journal is the artefact the per-container counts and the next run's exposure window are read
     * back from, so a run that could not write its entry - an unwritable log directory under the console
     * user is the ordinary way - has to say so and exit non-zero rather than report a clean sweep.
     */
    public function testARunWhoseJournalCouldNotBeWrittenSaysSoAndExitsNonZero(): void
    {
        $this->ring($this->old);
        $this->makeObject('journal-unwritable');
        $unwritable = sys_get_temp_dir() . '/rotation-no-such-dir-' . bin2hex(random_bytes(4)) . '/run.journal';

        $this->ring($this->new, $this->old);
        $tester = new CommandTester(new RotateEncryptionKeyCommand($this->sweeper(), $this->provider()));
        $exit = $tester->execute(['--journal' => $unwritable, '--json' => true]);

        $this->assertNotSame(0, $exit, 'a run that kept no record of itself must not exit 0');
        $this->assertFileDoesNotExist($unwritable);
        $summary = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotNull($summary['journal_error']);
        $this->assertStringContainsString($unwritable, (string) $summary['journal_error']);
        // and the report the operator now needs is still there, because the sweep did happen
        $this->assertSame(6, $this->sumOf($summary['rewritten']));
    }

    /**
     * The persistent element cache is disabled for model tests, so it is turned on around this one
     * deliberately: with it off nothing is ever cached and the eviction below could not fail.
     */
    public function testASweepClearsTheElementCacheOfTheObjectsItRewrote(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('cached');
        $cacheKey = ElementService::getElementCacheTag('object', $object->getId());

        $this->forceSavingAndLoadingFromCache($object, function () use ($cacheKey): void {
            $this->assertNotFalse(Cache::load($cacheKey), 'the object must be cached before the sweep');

            $this->ring($this->new, $this->old);
            $this->sweeper()->sweep(journalPath: $this->journal());

            $this->assertFalse(
                Cache::load($cacheKey),
                'a cached copy carrying only old-key ciphertext must not outlive the sweep'
            );
        });

        $this->ring($this->new);
        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * A run that writes nothing still has to evict what it read. This is the second half of the
     * interrupted run: the run that died clears nothing at its end, and the run that finishes it finds
     * every row already current — so with eviction driven by what a run WROTE, a cached copy holding
     * only the retired key's ciphertext outlives the pair of runs that together report a clean sweep.
     */
    public function testARunThatRewroteNothingStillEvictsTheObjectsItVisited(): void
    {
        $this->ring($this->old);
        $object = $this->makeObject('cached-converged');
        $cacheKey = ElementService::getElementCacheTag('object', $object->getId());

        $this->ring($this->new, $this->old);
        $this->sweeper()->sweep(journalPath: $this->journal());

        $this->forceSavingAndLoadingFromCache($object, function () use ($cacheKey): void {
            $this->assertNotFalse(Cache::load($cacheKey), 'the object must be cached before the second run');

            $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();

            $this->assertSame(0, $this->sumOf($report['rewritten']), 'the sweep has converged, so this run writes nothing');
            $this->assertFalse(
                Cache::load($cacheKey),
                'a run that found everything current must still evict the copies it visited'
            );
        });

        $this->ring($this->new);
        $this->assertSame($this->expectedPlains(), $this->plains($object->getId()));
    }

    /**
     * The window the journal claims for a retired key starts where this instance can show it started:
     * the rotation that made that key current, which is the entry the previous run wrote. Nothing here
     * dates the key the FIRST rotation retires, so that entry carries no start at all — the age of the
     * oldest object is not a fact about a key.
     */
    public function testTheExposureWindowStartsAtTheRotationThatMadeTheRetiredKeyCurrent(): void
    {
        $journal = $this->journal();
        $third = Key::createNewRandomKey()->saveToAsciiSafeString();

        $this->ring($this->old);
        $this->makeObject('exposure-window');

        $this->ring($this->new, $this->old);
        $this->sweeper()->sweep(journalPath: $journal);

        $this->ring($third, $this->new);
        $this->sweeper()->sweep(journalPath: $journal);

        [$first, $second] = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($journal, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        );

        $this->assertNull($first['exposure_window']['from'], 'nothing dates the key the first rotation retires');
        $this->assertSame(
            date('Y-m-d', (int) strtotime($first['date'])),
            $second['exposure_window']['from'],
            'the retired key became current with the rotation the first entry records'
        );
    }

    /**
     * The window is ONE window over every retired key of the ring, so a key the journal cannot date
     * leaves it without a start. Rotating [B, A] to [C, B, A] is the ordinary case: the journal holds
     * the rotation that made B current and nothing that dates the original instance key A, which no
     * rotation ever made current. Answering B's date for a window that also covers A claims an
     * exposure shorter than the one that happened.
     */
    public function testTheExposureWindowHasNoStartWhileOneRetiredKeyIsUndated(): void
    {
        $journal = $this->journal();
        $third = Key::createNewRandomKey()->saveToAsciiSafeString();

        $this->ring($this->old);
        $this->makeObject('exposure-window-undated');

        $this->ring($this->new, $this->old);
        $this->sweeper()->sweep(journalPath: $journal);

        // the old key STAYS in the ring: this run retires two keys and the journal dates one of them
        $this->ring($third, $this->new, $this->old);
        $this->sweeper()->sweep(journalPath: $journal);

        [$first, $second] = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($journal, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        );

        $this->assertCount(2, $second['retired_key_ids']);
        $this->assertContains(
            $first['current_key_ids'][0],
            $second['retired_key_ids'],
            'the key the first run made current is one of the two this run retires'
        );
        $this->assertNull(
            $second['exposure_window']['from'],
            'the other retired key is dated by nothing, so the combined window has no start'
        );
    }
}
