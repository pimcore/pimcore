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

namespace Pimcore\Tests\Model\Config;

use Pimcore;
use Pimcore\Bundle\CoreBundle\Command\CopyConfigToSettingsStoreCommand;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Config\SettingsStoreCopy\SettingsStoreGateway;
use Pimcore\Config\SettingsStoreCopy\SystemSettingsConfigProvider;
use Pimcore\Model\Tool\SettingsStore;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The entry written by `pimcore:config:copy-to-settings-store` is what the system settings read
 * with the read target `settings-store` (as the test configuration sets it).
 */
class CopyConfigToSettingsStoreTest extends ModelTestCase
{
    private const SCOPE = 'pimcore_system_settings';

    private const ID = 'system_settings';

    private const TEST_DOMAIN = 'copied-system-settings.test';

    private ?string $originalEntry = null;

    private string $emptyDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $entry = SettingsStore::get(self::ID, self::SCOPE);
        $this->originalEntry = $entry !== null ? (string) $entry->getData() : null;
        SettingsStore::delete(self::ID, self::SCOPE);

        $this->emptyDirectory = sys_get_temp_dir() . '/copy-config-to-settings-store-' . uniqid();
        mkdir($this->emptyDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->originalEntry !== null) {
            SettingsStore::set(self::ID, $this->originalEntry, SettingsStore::TYPE_STRING, self::SCOPE);
        } else {
            SettingsStore::delete(self::ID, self::SCOPE);
        }

        rmdir($this->emptyDirectory);
        RuntimeCache::clear();

        parent::tearDown();
    }

    public function testCopiedSystemSettingsAreReadFromTheSettingsStore(): void
    {
        $config = Pimcore::getContainer()->getParameter('pimcore.config');
        // the YAML files of the installation running the test do not matter here
        $config['config_location']['system_settings']['write_target']['options']['directory'] = $this->emptyDirectory;
        $config['config_location']['system_settings']['read_target']['options']['directory'] = null;
        // tells the copy apart from the container configuration the settings fall back to
        $config['general']['domain'] = self::TEST_DOMAIN;

        $tester = new CommandTester(new CopyConfigToSettingsStoreCommand(
            [new SystemSettingsConfigProvider($config)],
            new SettingsStoreGateway()
        ));
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $settings = SystemSettingsConfig::get();
        $this->assertSame(self::TEST_DOMAIN, $settings['general']['domain']);
        unset($settings['writeable']);
        $this->assertEquals(SystemSettingsConfig::extractSystemSettings($config), $settings);
    }
}
