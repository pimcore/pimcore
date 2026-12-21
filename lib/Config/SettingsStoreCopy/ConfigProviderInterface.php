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

/**
 * A setting that `bin/console pimcore:config:copy-to-settings-store` copies from the Symfony
 * configuration into the settings store, so that its `config_location` can be switched to
 * `settings-store` without losing the configured values.
 *
 * Services implementing this interface are tagged with `pimcore.config.settings_store_copy_provider`
 * automatically, in any bundle.
 */
interface ConfigProviderInterface
{
    /**
     * Short name of the setting, used as the heading of its section in the output of the command.
     */
    public function getName(): string;

    /**
     * Scope of the settings store entry the setting is read from with the read target `settings-store`.
     */
    public function getSettingsStoreScope(): string;

    /**
     * Id of the settings store entry the setting is read from with the read target `settings-store`.
     */
    public function getSettingsStoreId(): string;

    /**
     * Path of the `config_location` node of the setting, e.g. `pimcore.config_location.system_settings`.
     * The command prints the targets to set under it.
     */
    public function getConfigLocationPath(): string;

    /**
     * The values as the Symfony configuration holds them now, in the form the setting reads from
     * its settings store entry. The command stores them JSON encoded.
     *
     * @throws ConfigNotLoadedException when the configuration of this process does not hold the
     *                                  configured values, e.g. because a configuration file of the
     *                                  setting is not loaded with the current targets
     */
    public function getValues(): array;
}
