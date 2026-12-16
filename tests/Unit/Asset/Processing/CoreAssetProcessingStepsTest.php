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

namespace Pimcore\Tests\Unit\Asset\Processing;

use Pimcore\Asset\Processing\AssetProcessingStepInterface;
use Pimcore\Asset\Processing\CoreAssetProcessingSteps;
use Pimcore\Tests\Support\Test\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;
use function array_map;
use function dirname;
use function in_array;
use function rsort;
use function sort;

/**
 * The steps core ships are declared twice: in {@see CoreAssetProcessingSteps} for code that creates the handler without the
 * container, and as tagged services. Both have to stay the same.
 */
class CoreAssetProcessingStepsTest extends TestCase
{
    public function testStepsAreOrderedByPriority(): void
    {
        $priorities = array_map(
            static fn (AssetProcessingStepInterface $step): int => $step::getDefaultPriority(),
            CoreAssetProcessingSteps::create(new NullLogger())
        );

        $sorted = $priorities;
        rsort($sorted);
        self::assertSame($sorted, $priorities);
    }

    public function testEveryCoreStepIsATaggedService(): void
    {
        $services = $this->services();
        $declared = [];
        foreach ($services as $id => $definition) {
            if (in_array(AssetProcessingStepInterface::TAG, (array) ($definition['tags'] ?? []), true)) {
                $declared[] = $id;
            }
        }

        $created = array_map(
            static fn (AssetProcessingStepInterface $step): string => $step::class,
            CoreAssetProcessingSteps::create(new NullLogger())
        );

        sort($declared);
        sort($created);
        self::assertSame($created, $declared);
    }

    public function testHandlerReceivesTheTaggedStepsOrderedByTheirDefaultPriority(): void
    {
        $arguments = $this->services()['Pimcore\Messenger\Handler\AssetUpdateTasksHandler']['arguments'];
        $steps = $arguments[3] ?? null;

        self::assertInstanceOf(TaggedValue::class, $steps);
        self::assertSame('tagged_iterator', $steps->getTag());
        self::assertSame(
            ['tag' => AssetProcessingStepInterface::TAG, 'default_priority_method' => 'getDefaultPriority'],
            $steps->getValue()
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function services(): array
    {
        $file = dirname(__DIR__, 4) . '/bundles/CoreBundle/config/message_handler.yaml';

        return Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS)['services'];
    }
}
