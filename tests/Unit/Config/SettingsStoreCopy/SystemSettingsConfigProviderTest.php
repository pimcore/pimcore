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

namespace Pimcore\Tests\Unit\Config\SettingsStoreCopy;

use Codeception\Test\Unit;
use FilesystemIterator;
use Pimcore\Config\SettingsStoreCopy\ConfigNotLoadedException;
use Pimcore\Config\SettingsStoreCopy\SystemSettingsConfigProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The system settings saved in Studio with the write target `symfony-config` are a YAML file in
 * var/config/system_settings. The kernel does not import that directory any more as soon as the
 * write target is `settings-store` (with or without a read target), so copying the container values
 * then would store the defaults instead of the saved settings.
 */
class SystemSettingsConfigProviderTest extends Unit
{
    private string $tmpDir;

    private string $writeDirectory;

    protected function _before(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/system-settings-provider-test-' . uniqid();
        $this->writeDirectory = $this->tmpDir . '/var/config/system_settings';
        mkdir($this->writeDirectory, 0777, true);
    }

    protected function _after(): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tmpDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tmpDir);
    }

    public function testValuesAreTheSystemSettingsSectionsOfTheConfiguration(): void
    {
        $this->writeSavedSettingsFile();
        $provider = new SystemSettingsConfigProvider($this->config('symfony-config', null));

        $this->assertSame($this->systemSettings(), $provider->getValues());
    }

    public function testEntryIsTheOneTheSystemSettingsAreReadFrom(): void
    {
        $provider = new SystemSettingsConfigProvider($this->config('symfony-config', null));

        $this->assertSame('pimcore_system_settings', $provider->getSettingsStoreScope());
        $this->assertSame('system_settings', $provider->getSettingsStoreId());
        $this->assertSame('pimcore.config_location.system_settings', $provider->getConfigLocationPath());
        $this->assertSame('System settings', $provider->getName());
    }

    public function testRefusesWhenOnlyTheWriteTargetIsTheSettingsStoreAndAFileIsNotLoaded(): void
    {
        $this->writeSavedSettingsFile();
        $provider = new SystemSettingsConfigProvider($this->config('settings-store', null));

        $exception = $this->captureNotLoaded($provider);

        $this->assertStringContainsString($this->writeDirectory, $exception->getMessage());
        $this->assertStringContainsString('symfony-config', $exception->getMessage());
    }

    public function testRefusesWhenBothTargetsAreTheSettingsStoreAndAFileIsNotLoaded(): void
    {
        $this->writeSavedSettingsFile();
        $provider = new SystemSettingsConfigProvider($this->config('settings-store', 'settings-store'));

        $exception = $this->captureNotLoaded($provider);

        $this->assertStringContainsString($this->writeDirectory . '/system_settings.yaml', $exception->getMessage());
    }

    public function testRefusesWhenTheWriteTargetIsDisabledAndAFileIsNotLoaded(): void
    {
        $this->writeSavedSettingsFile();
        $provider = new SystemSettingsConfigProvider($this->config('disabled', null));

        $exception = $this->captureNotLoaded($provider);

        $this->assertStringContainsString($this->writeDirectory . '/system_settings.yaml', $exception->getMessage());
    }

    public function testRefusesForAFileInTheDirectoryOfTheReadTarget(): void
    {
        $readDirectory = $this->tmpDir . '/custom/system_settings';
        mkdir($readDirectory, 0777, true);
        file_put_contents($readDirectory . '/system_settings.yml', "pimcore: {}\n");
        $provider = new SystemSettingsConfigProvider(
            $this->config('settings-store', 'settings-store', $readDirectory)
        );

        $exception = $this->captureNotLoaded($provider);

        $this->assertStringContainsString($readDirectory, $exception->getMessage());
    }

    public function testCopiesWhenTheSettingsStoreIsTheTargetAndNoFileIsLeft(): void
    {
        $provider = new SystemSettingsConfigProvider($this->config('settings-store', 'settings-store'));

        $this->assertSame($this->systemSettings(), $provider->getValues());
    }

    public function testCopiesWhenTheDirectoryDoesNotExist(): void
    {
        rmdir($this->writeDirectory);
        $provider = new SystemSettingsConfigProvider($this->config('settings-store', null));

        $this->assertSame($this->systemSettings(), $provider->getValues());
    }

    public function testCopiesWhenTheReadTargetIsSymfonyConfig(): void
    {
        $this->writeSavedSettingsFile();
        $provider = new SystemSettingsConfigProvider($this->config('settings-store', 'symfony-config'));

        $this->assertSame($this->systemSettings(), $provider->getValues());
    }

    private function captureNotLoaded(SystemSettingsConfigProvider $provider): ConfigNotLoadedException
    {
        try {
            $provider->getValues();
        } catch (ConfigNotLoadedException $exception) {
            return $exception;
        }

        $this->fail('The values were returned although the saved system settings are not loaded.');
    }

    private function writeSavedSettingsFile(): void
    {
        file_put_contents(
            $this->writeDirectory . '/system_settings.yaml',
            "pimcore:\n    general:\n        domain: saved.example.org\n"
        );
    }

    private function systemSettings(): array
    {
        return [
            'general' => [
                'domain' => 'example.org',
                'valid_languages' => ['en', 'de'],
                'timezone' => 'Europe/Vienna',
            ],
            'documents' => [
                'versions' => ['days' => null, 'steps' => 10],
                'error_pages' => ['default' => '/error', 'localized' => []],
            ],
            'objects' => ['versions' => ['days' => 30, 'steps' => null]],
            'assets' => ['versions' => ['days' => null, 'steps' => 5]],
            'email' => ['debug' => ['email_addresses' => 'debug@example.org']],
        ];
    }

    /**
     * The processed `pimcore` configuration, as the parameter `pimcore.config` holds it: the read
     * target is never missing, as the node has defaults.
     */
    private function config(?string $writeType, ?string $readType, ?string $readDirectory = null): array
    {
        return $this->systemSettings() + [
            'translations' => ['case_insensitive' => false],
            'config_location' => [
                'system_settings' => [
                    'write_target' => [
                        'type' => $writeType,
                        'options' => ['directory' => $this->writeDirectory],
                    ],
                    'read_target' => [
                        'type' => $readType,
                        'options' => ['directory' => $readDirectory],
                    ],
                ],
            ],
        ];
    }
}
