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

namespace Pimcore\Tests\Unit\Document\Editable;

use Pimcore\Document\Editable\EditmodeEditableDefinitionCollector;
use Pimcore\Model\Document\Editable\Block;
use Pimcore\Tests\Support\Test\TestCase;

/**
 * In editmode, Block::getIterator() renders the hidden "add entry" template in one extra pass with the
 * placeholder index 1000000. Templates build editable names from the block index, e.g.
 * "details" ~ _block.getCurrentIndex() or "details" ~ i, so the index they see in that pass has to be
 * the placeholder index in every spelling - otherwise the editor cannot recognize and replace it.
 */
final class BlockPlaceholderIndexTest extends TestCase
{
    private const PLACEHOLDER_INDEX = 1000000;

    protected bool $cleanupDbInSetup = false;

    protected function needsDb(): bool
    {
        return false;
    }

    /**
     * @return array<string, array{0: int[]}>
     */
    public static function storedIndicesProvider(): array
    {
        return [
            'empty block' => [[]],
            'one item' => [[1]],
            'several items' => [[3, 5, 1]],
        ];
    }

    /**
     * @dataProvider storedIndicesProvider
     *
     * @param int[] $stored
     */
    public function testPlaceholderPassSeesThePlaceholderIndexInEverySpelling(array $stored): void
    {
        $passes = $this->iterate($stored);

        $this->assertCount(count($stored) + 1, $passes, 'one pass per stored item plus the placeholder pass');

        $placeholder = array_pop($passes);
        $this->assertSame(self::PLACEHOLDER_INDEX, $placeholder['value'], 'iterator value of the placeholder pass');
        $this->assertSame(self::PLACEHOLDER_INDEX, $placeholder['currentIndex'], '_block.getCurrentIndex() of the placeholder pass');
        $this->assertSame(count($stored), $placeholder['key'], 'the placeholder pass keeps its position behind the stored items');
    }

    /**
     * @dataProvider storedIndicesProvider
     *
     * @param int[] $stored
     */
    public function testStoredItemsKeepTheirIndex(array $stored): void
    {
        $passes = $this->iterate($stored);
        array_pop($passes);

        $this->assertSame($stored, array_column($passes, 'value'));
        $this->assertSame($stored, array_column($passes, 'currentIndex'));
        $this->assertSame(array_keys($stored), array_column($passes, 'key'));
    }

    public function testCurrentIndexIsBackToTheStoredIndexAfterThePlaceholderPass(): void
    {
        $block = $this->createBlock([3, 5, 1]);
        $this->consume($block);

        $block->setCurrent(0);
        $this->assertSame(3, $block->getCurrentIndex());
        $block->setCurrent(2);
        $this->assertSame(1, $block->getCurrentIndex());
        $this->assertSame([3, 5, 1], $block->getData());
    }

    public function testThereIsNoPlaceholderPassOutsideOfEditmode(): void
    {
        $block = $this->createBlock([3, 5]);
        $block->setEditmode(false);

        $this->assertSame([3, 5], array_column($this->consume($block), 'value'));
    }

    /**
     * @param int[] $stored
     *
     * @return list<array{key: int, value: int, currentIndex: int}>
     */
    private function iterate(array $stored): array
    {
        return $this->consume($this->createBlock($stored));
    }

    /**
     * Mirrors what the compiled {% pimcoreblock %} tag does for every pass:
     * foreach ($block->getIterator() as $key => $index) { $block->setCurrent($key); ... }
     *
     * @return list<array{key: int, value: int, currentIndex: int}>
     */
    private function consume(Block $block): array
    {
        $passes = [];

        ob_start();

        try {
            foreach ($block->getIterator() as $key => $value) {
                $block->setCurrent($key);
                $passes[] = ['key' => $key, 'value' => $value, 'currentIndex' => $block->getCurrentIndex()];
            }
        } finally {
            ob_end_clean();
        }

        return $passes;
    }

    /**
     * @param int[] $stored
     */
    private function createBlock(array $stored): Block
    {
        $block = new Block();
        $block->setName('content');
        $block->setRealName('content');
        $block->setConfig([]);
        $block->setEditmode(true);
        $block->setEditableDefinitionCollector(new EditmodeEditableDefinitionCollector());
        $block->setDataFromEditmode($stored);

        return $block;
    }
}
