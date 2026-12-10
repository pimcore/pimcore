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

namespace Pimcore\Tests\Unit\Model\DataObject\Classificationstore;

use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Tests\Support\Test\TestCase;

/**
 * Who owns an option's LABEL when a group narrows the option list.
 *
 * This is the premise {@see \Pimcore\Model\DataObject\Classificationstore\OptionLabelResolver}
 * rests on: a stored option label is addressed by (key id, option value) with no group in it. That
 * only holds because a group's `options` override is a value SELECTOR - whichever of its two shapes
 * it takes, the pairs that survive are the key's own - so two groups can never disagree on the
 * label of one value.
 */
class OptionSubsetLabelOwnershipTest extends TestCase
{
    private const KEY_NAME = 'rim';

    private const OPTIONS = 'options';

    private const ALLOY = ['key' => 'Alloy', 'value' => 'alloy'];

    private const STEEL = ['key' => 'Steel', 'value' => 'steel'];

    private const CARBON = ['key' => 'Carbon', 'value' => 'carbon'];

    /**
     * The same two values as the key's, labelled differently by the group.
     */
    private const RELABELLED = [
        ['key' => 'Group alloy', 'value' => 'alloy'],
        ['key' => 'Group carbon', 'value' => 'carbon'],
    ];

    public function testAnOverrideOfPairsSelectsByValueAndKeepsTheKeysLabels(): void
    {
        $relation = $this->relation();
        $relation->setDefinitionOverride([self::OPTIONS => self::RELABELLED]);

        $this->assertSame(
            [self::ALLOY, self::CARBON],
            $this->effectiveOptions($relation)
        );
    }

    /**
     * The other shape: bare values, a permitted subset whose labels stay with the key.
     */
    public function testAnOverrideOfBareValuesKeepsTheKeysLabels(): void
    {
        $relation = $this->relation();
        $relation->setDefinitionOverride([self::OPTIONS => ['alloy', 'carbon']]);

        $this->assertSame(
            [self::ALLOY, self::CARBON],
            $this->effectiveOptions($relation)
        );
    }

    /**
     * The two shapes are interchangeable as far as a label is concerned, which is what lets the
     * group stay out of an option label's address.
     */
    public function testBothShapesOfOverrideProduceTheSameLabels(): void
    {
        $byPairs = $this->relation();
        $byPairs->setDefinitionOverride([self::OPTIONS => self::RELABELLED]);

        $byValues = $this->relation();
        $byValues->setDefinitionOverride([self::OPTIONS => ['alloy', 'carbon']]);

        $this->assertSame($this->effectiveOptions($byPairs), $this->effectiveOptions($byValues));
    }

    /**
     * The list a provider hands over is narrowed the same way, so a group cannot relabel one of its
     * entries either.
     */
    public function testAProvidedListIsNarrowedByValueToo(): void
    {
        $relation = $this->relation();
        $relation->setDefinitionOverride([self::OPTIONS => self::RELABELLED]);

        $provided = [self::ALLOY, self::STEEL, self::CARBON];

        $this->assertSame([self::ALLOY, self::CARBON], $relation->applyOptionSubset($provided));
    }

    /**
     * An assignment that narrows nothing is handed the list whole.
     */
    public function testAnAssignmentWithoutASubsetChangesNothing(): void
    {
        $provided = [self::ALLOY, self::STEEL, self::CARBON];

        $this->assertSame($provided, $this->relation()->applyOptionSubset($provided));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function effectiveOptions(KeyGroupRelation $relation): array
    {
        return $relation->getEffectiveDefinitionData()[self::OPTIONS] ?? [];
    }

    private function relation(): KeyGroupRelation
    {
        $definition = new Select();
        $definition->setName(self::KEY_NAME);
        $definition->setOptions([self::ALLOY, self::STEEL, self::CARBON]);

        $relation = new KeyGroupRelation();
        $relation->setGroupId(1);
        $relation->setKeyId(2);
        $relation->setType($definition->getFieldType());
        $relation->setDefinition((string) json_encode($definition));

        return $relation;
    }
}
