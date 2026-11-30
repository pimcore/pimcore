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

namespace Pimcore\Tests\Unit\GenericExecutionEngineBundle\DependencyInjection;

use Pimcore\Bundle\GenericExecutionEngineBundle\DependencyInjection\Configuration;
use Pimcore\Tests\Support\Test\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

class ConfigurationTest extends TestCase
{
    public function testCleanupIsDisabledWithoutLimitsByDefault(): void
    {
        $config = $this->process([]);

        $this->assertSame(
            ['enabled' => false, 'older_than_days' => null, 'max_entries' => null],
            $config['cleanup']
        );
    }

    public function testCleanupAcceptsLimits(): void
    {
        $config = $this->process(['cleanup' => ['enabled' => true, 'older_than_days' => 30, 'max_entries' => 5000]]);

        $this->assertSame(
            ['enabled' => true, 'older_than_days' => 30, 'max_entries' => 5000],
            $config['cleanup']
        );
    }

    public function testCleanupAcceptsExplicitNullLimits(): void
    {
        $config = $this->process(['cleanup' => ['older_than_days' => null, 'max_entries' => null]]);

        $this->assertNull($config['cleanup']['older_than_days']);
        $this->assertNull($config['cleanup']['max_entries']);
    }

    public function testRejectsNegativeAndNonIntegerLimits(): void
    {
        foreach ([-1, '30', 1.5, true] as $invalid) {
            foreach (['older_than_days', 'max_entries'] as $key) {
                try {
                    $this->process(['cleanup' => [$key => $invalid]]);
                    $this->fail(sprintf('%s: %s should be rejected', $key, var_export($invalid, true)));
                } catch (InvalidConfigurationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testRejectsZeroDays(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['cleanup' => ['older_than_days' => 0]]);
    }

    public function testRejectsZeroMaxEntries(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['cleanup' => ['max_entries' => 0]]);
    }

    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$config]);
    }
}
