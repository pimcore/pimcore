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

/**
 * The marker that tells whether a field collection item was stored, and so whether the default values of its
 * fields still apply (pimcore/pimcore#6359). It travels with the item into versions and the cache; data
 * serialized before the marker existed counts as stored, so no stored data changes by itself.
 */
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
        // what a version or a cache entry written before the marker existed holds: the item's properties only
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
