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

namespace Pimcore\Config\SettingsStoreCopy;

use Pimcore\Bundle\CoreBundle\DependencyInjection\ConfigurationHelper;
use Pimcore\Config\LocationAwareConfigRepository;
use Pimcore\SystemSettingsConfig;

/**
 * The system settings, for `pimcore:config:copy-to-settings-store`.
 *
 * @internal
 */
final readonly class SystemSettingsConfigProvider implements ConfigProviderInterface
{
    /**
     * The entry {@see SystemSettingsConfig} reads the system settings from.
     */
    private const SCOPE = 'pimcore_system_settings';

    private const ID = 'system_settings';

    /**
     * @param array $config the processed `pimcore` configuration (parameter `pimcore.config`)
     */
    public function __construct(private array $config)
    {
    }

    public function getName(): string
    {
        return 'System settings';
    }

    public function getSettingsStoreScope(): string
    {
        return self::SCOPE;
    }

    public function getSettingsStoreId(): string
    {
        return self::ID;
    }

    public function getConfigLocationPath(): string
    {
        return 'pimcore.' . LocationAwareConfigRepository::CONFIG_LOCATION . '.' . self::ID;
    }

    public function getValues(): array
    {
        $storageConfig = $this->config[LocationAwareConfigRepository::CONFIG_LOCATION][self::ID] ?? [];

        $notLoadedFiles = $this->isDirectoryImported($storageConfig) ? [] : $this->findFiles($storageConfig);
        if ($notLoadedFiles !== []) {
            throw new ConfigNotLoadedException(sprintf(
                'The system settings in %s are not loaded with the current targets of %s, so the ' .
                'configuration holds the defaults instead of them. To copy them, set %s.%s.%s to ' .
                '"%s" and remove %s.%s, clear the cache and run this command again.',
                implode(', ', $notLoadedFiles),
                $this->getConfigLocationPath(),
                $this->getConfigLocationPath(),
                LocationAwareConfigRepository::WRITE_TARGET,
                LocationAwareConfigRepository::TYPE,
                LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG,
                $this->getConfigLocationPath(),
                LocationAwareConfigRepository::READ_TARGET
            ));
        }

        return SystemSettingsConfig::extractSystemSettings($this->config);
    }

    /**
     * Whether the kernel imports the directory of the system settings YAML files, by the same
     * condition as {@see \Pimcore\Kernel::registerContainerConfiguration()}: not with the read target
     * `settings-store`, and not without a read target once the write target is not `symfony-config`.
     */
    private function isDirectoryImported(array $storageConfig): bool
    {
        $readTarget = $storageConfig[LocationAwareConfigRepository::READ_TARGET] ?? null;
        if ($readTarget === null) {
            return true;
        }

        $readType = $readTarget[LocationAwareConfigRepository::TYPE] ?? null;
        $writeType = $storageConfig[LocationAwareConfigRepository::WRITE_TARGET][LocationAwareConfigRepository::TYPE]
            ?? null;

        if ($readType === LocationAwareConfigRepository::LOCATION_SETTINGS_STORE) {
            return false;
        }

        return $readType === LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG
            || $writeType === LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG;
    }

    /**
     * The YAML files in the directories of both targets: Studio saved the settings to the one of the
     * write target, the kernel reads them from the one of the read target when it is set.
     *
     * @return list<string>
     */
    private function findFiles(array $storageConfig): array
    {
        $files = [];
        foreach ([LocationAwareConfigRepository::WRITE_TARGET, LocationAwareConfigRepository::READ_TARGET] as $target) {
            $options = $storageConfig[$target][LocationAwareConfigRepository::OPTIONS] ?? [];
            $directory = $options[LocationAwareConfigRepository::DIRECTORY] ?? null;
            if (!is_string($directory) || $directory === '') {
                continue;
            }

            $directory = rtrim($directory, '/\\');
            foreach (ConfigurationHelper::getSymfonyConfigFiles($directory, ['relativePath' => true]) as $file) {
                $files[] = $directory . '/' . $file;
            }
        }

        return array_values(array_unique($files));
    }
}
