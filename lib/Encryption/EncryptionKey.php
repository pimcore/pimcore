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

use Defuse\Crypto\Key;

/**
 * @internal
 */
final class EncryptionKey
{
    private readonly string $id;

    public function __construct(private readonly Key $key)
    {
        // the id is a fingerprint of the key's ascii form, so the same key has the same id on every machine
        $this->id = substr(hash('sha256', $key->saveToAsciiSafeString()), 0, 16);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getKey(): Key
    {
        return $this->key;
    }
}
