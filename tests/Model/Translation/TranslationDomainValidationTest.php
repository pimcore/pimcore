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

namespace Pimcore\Tests\Model\Translation;

use InvalidArgumentException;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Model\Translation;
use Pimcore\Tests\Support\Test\ModelTestCase;

final class TranslationDomainValidationTest extends ModelTestCase
{
    protected function tearDown(): void
    {
        RuntimeCache::clear();
        parent::tearDown();
    }

    public static function invalidDomains(): array
    {
        return [
            'sql payload' => ['messages WHERE 1=1 -- '],
            'backtick' => ['messages`x'],
            'unknown' => ['does_not_exist'],
            'newline' => ["messages\n"],
        ];
    }

    /**
     * @dataProvider invalidDomains
     */
    public function testGetByKeyRejectsInvalidDomain(string $domain): void
    {
        $this->expectException(InvalidArgumentException::class);
        Translation::getByKey('k', $domain);
    }

    /**
     * @dataProvider invalidDomains
     */
    public function testSetDomainRejectsInvalidDomain(string $domain): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Translation())->setDomain($domain);
    }

    public function testNothingIsCreatedForInvalidDomain(): void
    {
        $db = Db::get();

        try {
            Translation::getByKey('k', 'does_not_exist');
        } catch (InvalidArgumentException) {
        }
        self::assertSame(
            [],
            $db->fetchAllAssociative("SHOW TABLES LIKE 'translations_does_not_exist'")
        );
    }

    public function testGetByKeyValidDomainStillWorks(): void
    {
        $result = Translation::getByKey('k_nonexistent_xyz', 'messages');
        self::assertNull($result);
        self::assertNull(Translation::getByKey('k_nonexistent_xyz'));
    }

    public function testEmptyDomainFallsBackToDefault(): void
    {
        $t = new Translation();
        $t->setDomain('');
        self::assertSame('messages', $t->getDomain());
    }

    public function testSaveReadDeleteRoundTrip(): void
    {
        $t = new Translation();
        $t->setDomain('messages');
        $t->setKey('domain_validation_roundtrip');
        $t->setTranslations(['en' => 'hello']);
        $t->save();

        RuntimeCache::clear();
        $read = Translation::getByKey('domain_validation_roundtrip', 'messages');
        self::assertNotNull($read);
        self::assertSame('hello', $read->getTranslation('en'));

        $read->delete();
        RuntimeCache::clear();
        self::assertNull(Translation::getByKey('domain_validation_roundtrip', 'messages'));
    }
}
