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

namespace Pimcore\Tests\Unit\ProductRegistration;

use Defuse\Crypto\Key;
use Pimcore\ProductRegistration\RegistrationValidator;
use Pimcore\Tests\Support\Test\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

class RegistrationValidatorMismatchMessageTest extends TestCase
{
    public function testAHashMismatchNamesTheSecretAndSaysItIsNotTheDataKey(): void
    {
        $validator = new RegistrationValidator(Key::createNewRandomKey()->saveToAsciiSafeString(), 'instance-one');
        $productKey = base64_encode((string) json_encode([
            'payload' => json_encode(['id' => 'hash-of-another-instance']),
            'signature' => base64_encode('x'),
        ]));

        try {
            $validator->validateProductKey($productKey);
            $this->fail('a product key for another hash must be refused');
        } catch (InvalidConfigurationException $e) {
            $this->assertStringContainsString('PIMCORE_ENCRYPTION_SECRET', $e->getMessage());
            $this->assertStringContainsString('instance identifier', $e->getMessage());
            $this->assertStringContainsString('not the data key', $e->getMessage());
        }
    }
}
