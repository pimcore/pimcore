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

namespace Pimcore\Tests\Unit\CoreBundle\Command;

use Codeception\Test\Unit;
use Pimcore\Bundle\CoreBundle\Command\CopyConfigToSettingsStoreCommand;
use Pimcore\Config\SettingsStoreCopy\ConfigNotLoadedException;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use Pimcore\Config\SettingsStoreCopy\SettingsStoreGatewayInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Switching a setting from the Symfony configuration to the settings store needs an entry in the
 * settings store first; without it, the defaults are read once both targets are switched.
 */
class CopyConfigToSettingsStoreCommandTest extends Unit
{
    private const SCOPE = 'test_scope';

    private const ID = 'test_settings';

    private const VALUES = [
        'general' => ['domain' => 'example.org', 'valid_languages' => ['en', 'de']],
        'email' => [],
    ];

    /**
     * @var array<string, string> the settings store, data by "scope/id"
     */
    private array $entries = [];

    public function testCopiesTheValuesIntoAnEmptySettingsStore(): void
    {
        $tester = $this->runCommand([$this->provider()]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame([self::SCOPE . '/' . self::ID], array_keys($this->entries));
        $this->assertSame(self::VALUES, json_decode($this->entries[self::SCOPE . '/' . self::ID], true));
    }

    public function testPrintsTheConfigurationToSetAfterwards(): void
    {
        $tester = $this->runCommand([$this->provider()]);

        $display = $this->normalize($tester->getDisplay());
        $this->assertStringContainsString(
            "test:\n    config_location:\n        test_settings:\n"
            . "            write_target:\n                type: settings-store\n"
            . "            read_target:\n                type: settings-store\n",
            $display
        );
    }

    public function testLeavesAnExistingEntryAlone(): void
    {
        $this->entries[self::SCOPE . '/' . self::ID] = '{"saved":"in studio"}';

        $tester = $this->runCommand([$this->provider()]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame('{"saved":"in studio"}', $this->entries[self::SCOPE . '/' . self::ID]);
        $this->assertStringContainsString('--force', $this->normalize($tester->getDisplay()));
    }

    public function testOverwritesAnExistingEntryWhenForced(): void
    {
        $this->entries[self::SCOPE . '/' . self::ID] = '{"saved":"in studio"}';

        $tester = $this->runCommand([$this->provider()], ['--force' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(self::VALUES, json_decode($this->entries[self::SCOPE . '/' . self::ID], true));
    }

    public function testDryRunWritesNothingAndListsTheValues(): void
    {
        $tester = $this->runCommand([$this->provider()], ['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame([], $this->entries);
        $this->assertStringContainsString('domain: example.org', $this->normalize($tester->getDisplay()));
    }

    public function testFailsAndWritesNothingWhenTheValuesAreNotLoaded(): void
    {
        $tester = $this->runCommand([$this->provider(notLoaded: 'The file x.yaml is not loaded.')]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame([], $this->entries);
        $this->assertStringContainsString('The file x.yaml is not loaded.', $this->normalize($tester->getDisplay()));
    }

    public function testFailsWhenForcedToOverwriteWithValuesThatAreNotLoaded(): void
    {
        $this->entries[self::SCOPE . '/' . self::ID] = '{"saved":"in studio"}';

        $tester = $this->runCommand(
            [$this->provider(notLoaded: 'The file x.yaml is not loaded.')],
            ['--force' => true]
        );

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame('{"saved":"in studio"}', $this->entries[self::SCOPE . '/' . self::ID]);
    }

    /**
     * A run after the switch, e.g. in a deployment, while the old YAML file is still there.
     */
    public function testSucceedsForAnExistingEntryWhenTheValuesAreNotLoaded(): void
    {
        $this->entries[self::SCOPE . '/' . self::ID] = '{"saved":"in studio"}';

        $tester = $this->runCommand([$this->provider(notLoaded: 'The file x.yaml is not loaded.')]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame('{"saved":"in studio"}', $this->entries[self::SCOPE . '/' . self::ID]);
    }

    public function testCopiesTheOtherSettingsWhenOneIsNotLoaded(): void
    {
        $tester = $this->runCommand([
            $this->provider(notLoaded: 'The file x.yaml is not loaded.'),
            $this->provider(id: 'other_settings'),
        ]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame([self::SCOPE . '/other_settings'], array_keys($this->entries));
    }

    /**
     * @param list<ConfigProviderInterface> $providers
     * @param array<string, mixed> $input
     */
    private function runCommand(array $providers, array $input = []): CommandTester
    {
        $tester = new CommandTester(new CopyConfigToSettingsStoreCommand($providers, $this->settingsStore()));
        $tester->execute($input, ['decorated' => false]);

        return $tester;
    }

    private function normalize(string $display): string
    {
        return str_replace(PHP_EOL, "\n", $display);
    }

    private function settingsStore(): SettingsStoreGatewayInterface
    {
        $entries = &$this->entries;

        return new class($entries) implements SettingsStoreGatewayInterface {
            /**
             * @param array<string, string> $entries
             */
            public function __construct(private array &$entries)
            {
            }

            public function has(string $id, string $scope): bool
            {
                return isset($this->entries[$scope . '/' . $id]);
            }

            public function set(string $id, string $scope, string $data): void
            {
                $this->entries[$scope . '/' . $id] = $data;
            }
        };
    }

    private function provider(string $id = self::ID, ?string $notLoaded = null): ConfigProviderInterface
    {
        return new class($id, $notLoaded, self::SCOPE, self::VALUES) implements ConfigProviderInterface {
            public function __construct(
                private readonly string $id,
                private readonly ?string $notLoaded,
                private readonly string $scope,
                private readonly array $values,
            ) {
            }

            public function getName(): string
            {
                return 'Test settings ' . $this->id;
            }

            public function getSettingsStoreScope(): string
            {
                return $this->scope;
            }

            public function getSettingsStoreId(): string
            {
                return $this->id;
            }

            public function getConfigLocationPath(): string
            {
                return 'test.config_location.' . $this->id;
            }

            public function getValues(): array
            {
                if ($this->notLoaded !== null) {
                    throw new ConfigNotLoadedException($this->notLoaded);
                }

                return $this->values;
            }
        };
    }
}
