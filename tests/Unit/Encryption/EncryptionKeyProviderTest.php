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

namespace Pimcore\Tests\Unit\Encryption;

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\Key;
use Pimcore\Encryption\EncryptionKeyProvider;
use Pimcore\Tests\Support\Test\TestCase;

class EncryptionKeyProviderTest extends TestCase
{
    private const OTHER_NAMESPACE = 'other';

    private function newKey(): string
    {
        return Key::createNewRandomKey()->saveToAsciiSafeString();
    }

    public function testWithoutDataKeysTheCoreRingIsTheSecretAlone(): void
    {
        $secret = $this->newKey();
        $provider = new EncryptionKeyProvider($secret, null);

        $this->assertCount(1, $provider->getRing());
        $this->assertSame($secret, $provider->getCurrentKey()->getKey()->saveToAsciiSafeString());
        $this->assertCount(1, (new EncryptionKeyProvider($secret, ''))->getRing());
    }

    public function testDataKeysReplaceTheSecretAndTheFirstOneWrites(): void
    {
        [$new, $old] = [$this->newKey(), $this->newKey()];
        $provider = new EncryptionKeyProvider($this->newKey(), $new . ',' . $old);

        $this->assertCount(2, $provider->getRing());
        $written = $provider->encrypt('value', true);

        $this->assertSame('value', Crypto::decrypt($written, Key::loadFromAsciiSafeString($new), true));
        $this->expectException(CryptoException::class);
        Crypto::decrypt($written, Key::loadFromAsciiSafeString($old), true);
    }

    public function testEveryKeyHasAnIdAndTheProviderReportsWhichOneDecrypted(): void
    {
        [$new, $old] = [$this->newKey(), $this->newKey()];
        $provider = new EncryptionKeyProvider(null, $new . ',' . $old);
        [$newKey, $oldKey] = $provider->getRing();

        $this->assertNotSame($newKey->getId(), $oldKey->getId());
        $this->assertSame($oldKey, $provider->getKeyById($oldKey->getId()));

        $underNew = Crypto::encrypt('a', Key::loadFromAsciiSafeString($new), true);
        $underOld = Crypto::encrypt('b', Key::loadFromAsciiSafeString($old), true);

        $this->assertSame(['plain' => 'a', 'keyId' => $newKey->getId()], $provider->decryptWithKeyId($underNew, true));
        $this->assertSame(['plain' => 'b', 'keyId' => $oldKey->getId()], $provider->decryptWithKeyId($underOld, true));
    }

    public function testAnotherNamespaceHasItsOwnRingAndLeavesTheCoreRingAlone(): void
    {
        $secret = $this->newKey();
        $provider = new EncryptionKeyProvider($secret, null);
        $coreCipher = $provider->encrypt('core', true);
        $coreRing = array_map(static fn ($key): string => $key->getId(), $provider->getRing());

        $own = $this->newKey();
        $provider->registerNamespace(self::OTHER_NAMESPACE, [$own]);
        $ownCipher = $provider->encrypt('own', true, self::OTHER_NAMESPACE);

        $this->assertSame('own', $provider->decrypt($ownCipher, true, self::OTHER_NAMESPACE));
        $this->assertSame('own', Crypto::decrypt($ownCipher, Key::loadFromAsciiSafeString($own), true));
        $this->assertSame($coreRing, array_map(static fn ($key): string => $key->getId(), $provider->getRing()));
        $this->assertSame('core', $provider->decrypt($coreCipher, true));
    }
}
