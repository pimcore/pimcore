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

namespace Pimcore\Bundle\CoreBundle\Command;

use Exception;
use Pimcore\Config\LocationAwareConfigRepository;
use Pimcore\Config\SettingsStoreCopy\ConfigNotLoadedException;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use Pimcore\Config\SettingsStoreCopy\SettingsStoreGatewayInterface;
use Pimcore\Console\AbstractCommand;
use Pimcore\Console\Traits\DryRun;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
#[AsCommand(
    name: 'pimcore:config:copy-to-settings-store',
    description: 'Copy settings from the Symfony configuration into the settings store'
)]
final class CopyConfigToSettingsStoreCommand extends AbstractCommand
{
    use DryRun;

    /**
     * @param iterable<ConfigProviderInterface> $providers
     */
    public function __construct(
        private readonly iterable $providers,
        private readonly SettingsStoreGatewayInterface $settingsStore
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->configureDryRunOption('List what would be copied and write nothing');
        $this->addOption(
            'force',
            null,
            InputOption::VALUE_NONE,
            'Replace settings store entries that already exist'
        );
        $this->setHelp(
            'Copies settings such as the system settings from the Symfony configuration (YAML files, parameters ' .
            'and environment variables, as this process resolves them) into the settings store. Run it once ' .
            'before setting the write and read target of a setting to <comment>settings-store</comment>.' . "\n\n" .
            'An entry that already exists in the settings store is left unchanged, unless <comment>--force</comment> ' .
            'is given. The command changes no configuration and deletes no file.'
        );
    }

    /**
     * @throws Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $force = (bool) $input->getOption('force');
        $failed = false;
        $configLocationPaths = [];

        foreach ($this->providers as $provider) {
            $this->io->section($provider->getName());

            if ($this->copy($provider, $force)) {
                $configLocationPaths[] = $provider->getConfigLocationPath();
            } else {
                $failed = true;
            }
        }

        if ($configLocationPaths === [] && !$failed) {
            $this->io->warning('No settings are registered to be copied into the settings store.');

            return self::SUCCESS;
        }

        if ($configLocationPaths !== []) {
            $this->printNextSteps($configLocationPaths);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return bool false when the values could not be copied
     *
     * @throws Exception
     */
    private function copy(ConfigProviderInterface $provider, bool $force): bool
    {
        $id = $provider->getSettingsStoreId();
        $scope = $provider->getSettingsStoreScope();
        $entry = sprintf('scope "%s", id "%s"', $scope, $id);

        $exists = $this->settingsStore->has($id, $scope);
        if ($exists && !$force) {
            $this->io->writeln(sprintf(
                'The settings store already holds an entry (%s). It is left unchanged; ' .
                'run the command with --force to replace it with the values of the Symfony configuration.',
                $entry
            ));

            return true;
        }

        try {
            $values = $provider->getValues();
        } catch (ConfigNotLoadedException $exception) {
            $this->io->error($exception->getMessage());

            return false;
        }

        if ($this->isDryRun()) {
            $this->io->writeln($this->dryRunMessage(sprintf(
                'Would %s the entry (%s) with these values:',
                $exists ? 'replace' : 'create',
                $entry
            )));
            $this->io->writeln(Yaml::dump($values, 10, 4));

            return true;
        }

        $this->settingsStore->set($id, $scope, json_encode($values, JSON_THROW_ON_ERROR));
        $this->io->writeln(sprintf('%s the entry (%s).', $exists ? 'Replaced' : 'Created', $entry));

        return true;
    }

    /**
     * @param list<string> $configLocationPaths
     */
    private function printNextSteps(array $configLocationPaths): void
    {
        $configuration = [];
        foreach ($configLocationPaths as $path) {
            $configuration = array_replace_recursive($configuration, $this->buildTargetsConfiguration($path));
        }

        $this->io->section('Next steps');
        $this->io->writeln('Set both targets to the settings store and clear the cache:');
        $this->io->newLine();
        $this->io->writeln(Yaml::dump($configuration, 10, 4));
        $this->io->writeln([
            'Values of parameters and environment variables are copied as this process resolves them; ' .
            'the settings store does not follow later changes of them.',
            'Once the targets are switched, the YAML files of these settings under var/config are no longer ' .
            'read and can be removed.',
        ]);
    }

    private function buildTargetsConfiguration(string $configLocationPath): array
    {
        $configuration = [
            LocationAwareConfigRepository::WRITE_TARGET => [
                LocationAwareConfigRepository::TYPE => LocationAwareConfigRepository::LOCATION_SETTINGS_STORE,
            ],
            LocationAwareConfigRepository::READ_TARGET => [
                LocationAwareConfigRepository::TYPE => LocationAwareConfigRepository::LOCATION_SETTINGS_STORE,
            ],
        ];

        foreach (array_reverse(explode('.', $configLocationPath)) as $key) {
            $configuration = [$key => $configuration];
        }

        return $configuration;
    }
}
