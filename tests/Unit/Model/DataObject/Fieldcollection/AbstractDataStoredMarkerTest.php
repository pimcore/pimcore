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

namespace Pimcore\Tests\Unit\Model\DataObject\Fieldcollection;

use PHPUnit\Framework\TestCase;

final class AbstractDataStoredMarkerTest extends TestCase
{
    public function testItemCreatedInCodeIsNotStored(): void
    {
        $this->assertFalse((new StoredMarkerTestItem())->isStored());
    }

    public function testMarkStored(): void
    {
        $item = new StoredMarkerTestItem();

        $item->markStored();
        $this->assertTrue($item->isStored());

        $item->markStored(false);
        $this->assertFalse($item->isStored());
    }

    public function testNewItemStaysNewInTheCache(): void
    {
        $this->assertFalse($this->serializeAndRestore(new StoredMarkerTestItem(), false)->isStored());
    }

    public function testNewItemStaysNewInAVersion(): void
    {
        $this->assertFalse($this->serializeAndRestore(new StoredMarkerTestItem(), true)->isStored());
    }

    public function testStoredItemStaysStoredInTheCache(): void
    {
        $item = (new StoredMarkerTestItem())->markStored();

        $this->assertTrue($this->serializeAndRestore($item, false)->isStored());
    }

    public function testStoredItemStaysStoredInAVersion(): void
    {
        $item = (new StoredMarkerTestItem())->markStored();

        $this->assertTrue($this->serializeAndRestore($item, true)->isStored());
    }

    public function testItemSerializedWithoutTheMarkerCountsAsStored(): void
    {
        // as written before the marker existed
        $payload = sprintf(
            'O:%d:"%s":1:{s:8:"%sindex";i:3;}',
            strlen(StoredMarkerTestItem::class),
            StoredMarkerTestItem::class,
            "\0*\0"
        );

        $item = unserialize($payload);

        $this->assertInstanceOf(StoredMarkerTestItem::class, $item);
        $this->assertSame(3, $item->getIndex());
        $this->assertTrue($item->isStored());
    }

    private function serializeAndRestore(StoredMarkerTestItem $item, bool $inDumpState): StoredMarkerTestItem
    {
        $item->setInDumpState($inDumpState);
        $restored = unserialize(serialize($item));
        $this->assertInstanceOf(StoredMarkerTestItem::class, $restored);

        return $restored;
    }
}
