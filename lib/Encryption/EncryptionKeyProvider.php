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

namespace Pimcore\Encryption;

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\Key;
use Exception;
use InvalidArgumentException;

/**
 * The data keys of an instance: per namespace an ordered ring of keys, the first of which writes and
 * all of which read. The `core` ring is `PIMCORE_ENCRYPTION_DATA_KEYS` (comma separated) when that is
 * set, and `pimcore.encryption.secret` alone otherwise.
 *
 * @internal
 */
class EncryptionKeyProvider
{
    public const CORE_NAMESPACE = 'core';

    /**
     * @var array<string, list<string>> ascii safe keys, by namespace
     */
    private array $registered = [];

    /**
     * @var array<string, list<EncryptionKey>> the loaded rings, by namespace
     */
    private array $rings = [];

    public function __construct(
        private readonly ?string $secret,
        private readonly ?string $dataKeys = null,
    ) {
    }

    /**
     * @param list<string> $asciiKeys the first one writes, all of them read
     */
    public function registerNamespace(string $namespace, array $asciiKeys): void
    {
        if ($asciiKeys === []) {
            throw new InvalidArgumentException('A key ring needs at least one key');
        }

        $this->registered[$namespace] = $asciiKeys;
        unset($this->rings[$namespace]);
    }

    public function resetNamespace(string $namespace): void
    {
        unset($this->registered[$namespace], $this->rings[$namespace]);
    }

    /**
     * @return list<EncryptionKey>
     *
     * @throws Exception
     */
    public function getRing(string $namespace = self::CORE_NAMESPACE): array
    {
        if (isset($this->rings[$namespace])) {
            return $this->rings[$namespace];
        }

        $ring = [];
        foreach ($this->getAsciiKeys($namespace) as $ascii) {
            $ring[] = new EncryptionKey(Key::loadFromAsciiSafeString($ascii));
        }

        return $this->rings[$namespace] = $ring;
    }

    /**
     * @throws Exception
     */
    public function getCurrentKey(string $namespace = self::CORE_NAMESPACE): EncryptionKey
    {
        return $this->getRing($namespace)[0];
    }

    /**
     * @throws Exception
     */
    public function getKeyById(string $id, string $namespace = self::CORE_NAMESPACE): EncryptionKey
    {
        foreach ($this->getRing($namespace) as $key) {
            if ($key->getId() === $id) {
                return $key;
            }
        }

        throw new InvalidArgumentException(sprintf('No key with id "%s" in the "%s" ring', $id, $namespace));
    }

    /**
     * @throws Exception
     */
    public function encrypt(string $plain, bool $rawBinary = false, string $namespace = self::CORE_NAMESPACE): string
    {
        return Crypto::encrypt($plain, $this->getCurrentKey($namespace)->getKey(), $rawBinary);
    }

    /**
     * @throws Exception
     */
    public function decrypt(string $ciphertext, bool $rawBinary = false, string $namespace = self::CORE_NAMESPACE): string
    {
        return $this->decryptWithKeyId($ciphertext, $rawBinary, $namespace)['plain'];
    }

    /**
     * @return array{plain: string, keyId: string} the plaintext and the id of the key that decrypted it
     *
     * @throws Exception
     */
    public function decryptWithKeyId(
        string $ciphertext,
        bool $rawBinary = false,
        string $namespace = self::CORE_NAMESPACE
    ): array {
        $failure = null;
        foreach ($this->getRing($namespace) as $key) {
            try {
                return [
                    'plain' => Crypto::decrypt($ciphertext, $key->getKey(), $rawBinary),
                    'keyId' => $key->getId(),
                ];
            } catch (CryptoException $e) {
                $failure = $e;
            }
        }

        throw $failure ?? new InvalidArgumentException('The key ring is empty');
    }

    /**
     * @return list<string>
     */
    private function getAsciiKeys(string $namespace): array
    {
        if (isset($this->registered[$namespace])) {
            return $this->registered[$namespace];
        }

        if ($namespace !== self::CORE_NAMESPACE) {
            throw new InvalidArgumentException(sprintf('No key ring registered for namespace "%s"', $namespace));
        }

        $fromEnv = array_values(array_filter(
            array_map('trim', explode(',', (string) $this->dataKeys)),
            static fn (string $key): bool => $key !== ''
        ));

        return $fromEnv !== [] ? $fromEnv : [(string) $this->secret];
    }
}
