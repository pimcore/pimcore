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

use Closure;
use Defuse\Crypto\Key;
use Pimcore;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Encryption\EncryptionKeyProvider;
use Pimcore\Encryption\KeyRotationSweeper;
use Pimcore\Encryption\PayloadRewriter;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField as EncryptedFieldDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\MultiValue as MultiValueDefinition;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Csstore;
use Pimcore\Model\DataObject\Data\EncryptedField;
use Pimcore\Model\DataObject\Data\MultiValue as MultiValueEntry;
use Pimcore\Model\Version\Adapter\VersionStorageAdapterInterface;

/**
 * The key rotation sweep over a classification store running on the DOCUMENT engine, which is the
 * engine whose stored form the sweep cannot address by key: one JSON document per object, field and
 * group, carrying the ciphertext of every encrypted key of that group beside the ordinary values of
 * every other one.
 *
 * Two things follow from that and are pinned here, both of which the EAV fixture of
 * {@see \Pimcore\Tests\Model\DataType\EncryptedFieldContainersTest} cannot reach:
 *
 *  - which keys the sweep considers encrypted is a question about the definition that answers for a
 *    key's VALUE, not about the type the key is declared with
 *  - the document is rewritten whole, so the compare-and-swap that puts it back has to compare the
 *    bytes that were read and nothing weaker
 *
 * @group model.datatype.classificationstore
 */
class DocumentEngineKeyRotationTest extends AbstractBatchedRelationTest
{
    private const DOCUMENT_ENGINE = 'document';

    private const FIELDNAME = 'csstore';

    private const SECRET = 'a-secret-nobody-may-read';

    /** The plaintext of an ordinary sibling of the encrypted key, in the same group and document. */
    private const SIBLING = 'foo';

    /** The same text a concurrent editor saved with its capitalisation changed, and nothing else. */
    private const SIBLING_RECASED = 'Foo';

    private Classificationstore\GroupConfig $group;

    private Classificationstore\KeyConfig $sibling;

    private Csstore $object;

    private string $old;

    private string $new;

    /** @var list<string> */
    private array $tmpFiles = [];

    /** @var list<string> */
    private array $usedKeys = [];

    protected function getStoreEngine(): ?string
    {
        return self::DOCUMENT_ENGINE;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->old = (string) Pimcore::getContainer()->getParameter('pimcore.encryption.secret');
        $this->new = Key::createNewRandomKey()->saveToAsciiSafeString();

        $this->group = $this->createGroup('rotation');
        $this->sibling = $this->createKey('rotation_sibling');
        $this->assignKey($this->group, $this->sibling, 0);

        $this->object = new Csstore();
        $this->object->setParentId(1);
        $this->object->setKey('document-engine-rotation');
        $this->object->setPublished(true);

        $store = $this->object->getCsstore();
        $store->setLocalizedKeyValue($this->group->getId(), $this->sibling->getId(), self::SIBLING);
        $this->object->save();
    }

    protected function tearDown(): void
    {
        // guarded: setUp skips the whole class where the debug data holder is not registered, and
        // tearDown runs anyway
        if (isset($this->object)) {
            // while every key that wrote something is still in the ring: what this test leaves behind
            // would be unreadable to the next one
            $this->ring(...array_unique([$this->new, $this->old, ...$this->usedKeys]));
            $this->object->delete();
            $this->provider()->resetNamespace(EncryptionKeyProvider::CORE_NAMESPACE);
        }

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

    private function sweeper(?PayloadRewriter $rewriter = null): KeyRotationSweeper
    {
        $container = Pimcore::getContainer();

        return new KeyRotationSweeper(
            Db::get(),
            $this->provider(),
            $rewriter ?? $container->get(PayloadRewriter::class),
            $container->get(VersionStorageAdapterInterface::class)
        );
    }

    /**
     * A key defined as `multiValue<encryptedField<input>>`: it is stored with `type = 'multiValue'`,
     * because that is the type it is DECLARED with, and it encrypts.
     *
     * @return array{Classificationstore\KeyConfig, Input}
     */
    private function createWrappedEncryptedKey(string $name): array
    {
        $delegate = new Input();
        $delegate->setName($name);

        $encrypted = new EncryptedFieldDefinition();
        $encrypted->setName($name);
        $encrypted->setDelegateDatatype($delegate->getFieldType());
        $encrypted->setDelegate($delegate);

        $definition = new MultiValueDefinition();
        $definition->setDelegateDatatype($encrypted->getFieldType());
        $definition->setDelegate($encrypted);

        $key = $this->createKey($name, true, $definition);
        $this->assignKey($this->group, $key, 1);

        return [$key, $delegate];
    }

    private function storeSecret(Classificationstore\KeyConfig $key, Input $delegate, string $secret): void
    {
        $store = $this->reloadStore();
        $store->setKeyValues($this->group->getId(), $key->getId(), [
            new MultiValueEntry(new EncryptedField($delegate, $secret), null, null, 0),
        ]);
        $store->save();
    }

    private function reloadStore(): Classificationstore
    {
        RuntimeCache::clear();
        $this->object = Csstore::getById($this->object->getId(), ['force' => true]);

        return $this->object->getCsstore();
    }

    private function storedDocument(): string
    {
        return (string) Db::get()->fetchOne(
            'SELECT `values` FROM `object_classificationstore_doc_' . $this->object->getClass()->getId() . '`'
            . ' WHERE `id` = ? AND `fieldname` = ? AND `groupId` = ?',
            [$this->object->getId(), self::FIELDNAME, $this->group->getId()]
        );
    }

    /**
     * @param list<array{container: string, id: string, reason: string}> $failures
     *
     * @return list<array{container: string, id: string, reason: string}>
     */
    private function storeFailures(array $failures): array
    {
        return array_values(array_filter(
            $failures,
            static fn (array $failure): bool => $failure['container'] === 'classificationstore'
        ));
    }

    /**
     * The precondition both tests below rest on, and that neither of them could state: the write
     * actually put the wrapped secret in the document, encrypted.
     *
     * `assertStringNotContainsString(SECRET, ...)` cannot say it alone. A document that never
     * received the value contains the secret exactly as little as one that encrypted it, and
     * {@see self::storedDocument()} answers `''` for an object carrying no document row at all - so
     * a write that stored nothing passes that assertion, and the sweep assertions then report zero
     * without saying which half of the test is at fault: the store that was asked to hold the
     * value, or the sweep that was asked to find it.
     *
     * So the value is read back through the store first, under the key that wrote it - still the
     * current key at this point - and only then is the stored form required to hold no plaintext.
     */
    private function assertWrappedSecretIsStored(Classificationstore\KeyConfig $key): void
    {
        $values = $this->reloadStore()->getKeyValues($this->group->getId(), $key->getId());

        $this->assertCount(1, $values, 'the wrapped secret reached the store');
        $this->assertInstanceOf(EncryptedField::class, $values[0]);
        $this->assertSame(self::SECRET, $values[0]->getPlain(), 'and reads back under the key that wrote it');

        $document = $this->storedDocument();

        $this->assertNotSame('', $document, 'the store it reached is a document row');
        $this->assertStringNotContainsString(self::SECRET, $document, 'the secret is stored encrypted');
    }

    /**
     * A `multiValue` key declares the variants its values may carry and nothing about the values
     * themselves - what a slot holds is a value of the inner type - so a key wrapping an
     * `encryptedField` stores ciphertext while its own type is `multiValue`. A discovery reading the
     * `type` column found no such key: with no unwrapped encrypted key anywhere in the instance both
     * id lists stayed empty and the document table was never visited, so the run reported no
     * dependency at all on the retired key while the secret still needed it. The count asserted is a
     * DELTA, because what else the shared store holds is another test class's fixture.
     */
    public function testAKeyEncryptingBehindAMultiValueWrapperIsDiscoveredCountedAndSwept(): void
    {
        $this->ring($this->old);
        $before = $this->sweeper()->sweep(dryRun: true)->toArray();

        [$key, $delegate] = $this->createWrappedEncryptedKey('rotation_wrapped');
        $this->storeSecret($key, $delegate, self::SECRET);
        $this->assertWrappedSecretIsStored($key);

        $this->ring($this->new, $this->old);
        $dryRun = $this->sweeper()->sweep(dryRun: true)->toArray();

        $this->assertSame(
            $before['definitions']['classificationstore'] + 1,
            $dryRun['definitions']['classificationstore'],
            'a key that encrypts behind a wrapper is an encrypted-field definition like any other'
        );
        $this->assertGreaterThanOrEqual(
            1,
            $dryRun['requires_key'][$dryRun['retired_key_ids'][0]]['classificationstore'],
            'the wrapped secret is a value that still requires the retired key'
        );

        $report = $this->sweeper()->sweep(journalPath: $this->journal())->toArray();

        $this->assertSame([], $this->storeFailures($report['failed']));
        $this->assertGreaterThanOrEqual(1, $report['rewritten']['classificationstore']);
        $this->assertSame(
            0,
            $report['requires_key'][$report['retired_key_ids'][0]]['classificationstore'],
            'nothing in the store needs the retired key once the sweep has run'
        );

        $this->ring($this->new);
        $values = $this->reloadStore()->getKeyValues($this->group->getId(), $key->getId());

        $this->assertCount(1, $values);
        $this->assertInstanceOf(EncryptedField::class, $values[0]);
        $this->assertSame(self::SECRET, $values[0]->getPlain(), 'the wrapped secret reads under the new key alone');
    }

    /**
     * The compare-and-swap has to compare BYTES. `values` is LONGTEXT under `utf8mb4_unicode_520_ci`,
     * and the ciphertext of a value whose plaintext did not change is kept exactly as it was stored -
     * so a concurrent save that changes nothing but the capitalisation of an ordinary sibling writes a
     * document whose encrypted bytes are identical and whose text differs from the one the sweep read
     * only in case. Under that collation `values = ?` accepted it, and the UPDATE put the sweep's copy
     * back over a save that had already committed.
     */
    public function testAConcurrentSaveThatOnlyChangesCapitalisationIsNotOverwritten(): void
    {
        $this->ring($this->old);
        [$key, $delegate] = $this->createWrappedEncryptedKey('rotation_race');
        $this->storeSecret($key, $delegate, self::SECRET);
        $this->assertWrappedSecretIsStored($key);

        $this->ring($this->new, $this->old);
        $concurrent = function (): void {
            $store = $this->reloadStore();
            $store->setLocalizedKeyValue($this->group->getId(), $this->sibling->getId(), self::SIBLING_RECASED);
            $store->save();
        };

        $report = $this->sweeper($this->savingRewriter($concurrent))
            ->sweep(journalPath: $this->journal())
            ->toArray();

        $this->assertSame(
            self::SIBLING_RECASED,
            $this->reloadStore()->getLocalizedKeyValue($this->group->getId(), $this->sibling->getId()),
            'the save that committed while the sweep ran must not be rolled back by the sweep'
        );
        $this->assertSame(0, $report['rewritten']['classificationstore'], 'the document was not the one that was read');
        $this->assertStringContainsString(
            'changed while the sweep ran',
            json_encode($this->storeFailures($report['failed']), JSON_THROW_ON_ERROR),
            'a document the sweep could not write is reported rather than counted as current'
        );
        $this->assertGreaterThanOrEqual(
            1,
            $report['requires_key'][$report['retired_key_ids'][0]]['classificationstore'],
            'the value it could not rewrite still requires the retired key'
        );

        // and the next run converges on it, because that is what a failed compare-and-swap leaves
        $this->sweeper()->sweep(journalPath: $this->journal());

        $this->ring($this->new);
        $store = $this->reloadStore();
        $values = $store->getKeyValues($this->group->getId(), $key->getId());

        $this->assertInstanceOf(EncryptedField::class, $values[0]);
        $this->assertSame(self::SECRET, $values[0]->getPlain(), 'the secret reads under the new key alone');
        $this->assertSame(
            self::SIBLING_RECASED,
            $store->getLocalizedKeyValue($this->group->getId(), $this->sibling->getId())
        );
    }

    /**
     * A rewriter that performs the given save at the moment the sweep has read a text container and
     * has not yet written it: the window the compare-and-swap exists for. Once, and for a hex encoded
     * container only, so that a version payload - raw binary, and rewritten after the tables - does not
     * spend it.
     */
    private function savingRewriter(Closure $concurrent): PayloadRewriter
    {
        return new class($this->provider(), $concurrent) extends PayloadRewriter {
            private bool $saved = false;

            public function __construct(EncryptionKeyProvider $provider, private readonly Closure $concurrent)
            {
                parent::__construct($provider);
            }

            protected function encryptUnderCurrentKey(string $plain, bool $rawBinary, string $namespace): string
            {
                if (!$rawBinary && !$this->saved) {
                    $this->saved = true;
                    ($this->concurrent)();
                }

                return parent::encryptUnderCurrentKey($plain, $rawBinary, $namespace);
            }
        };
    }
}
