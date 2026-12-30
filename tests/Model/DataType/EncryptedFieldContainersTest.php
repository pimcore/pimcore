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

use Pimcore;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Data\BlockElement;
use Pimcore\Model\DataObject\Data\EncryptedField as EncryptedValue;
use Pimcore\Tests\Support\Test\ModelTestCase;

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

    private function makeObject(string $key): DataObject\Concrete
    {
        /** @var DataObject\Concrete $object */
        $object = new DataObject\EncryptedContainers();
        $object->setParentId(1);
        $object->setKey($key);
        $object->setPublished(true);

        $delegate = $this->blockDelegate();

        // Four containers take a plain string: the generated setter wraps it.
        $object->setPlainEncrypted('plain-value');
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

    private function csDelegate(): ClassDefinition\Data
    {
        $key = Classificationstore\KeyConfig::getById($this->keyId);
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
}
