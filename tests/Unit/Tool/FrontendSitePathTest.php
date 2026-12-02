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

namespace Pimcore\Tests\Unit\Tool;

use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Document;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tool\Frontend;

class FrontendSitePathTest extends TestCase
{
    protected function tearDown(): void
    {
        RuntimeCache::set('sites_path_mapping', null);
        parent::tearDown();
    }

    public function testGetSiteIdForDocumentMatchesOnSegmentBoundaries(): void
    {
        RuntimeCache::set('sites_path_mapping', ['/site1' => 1]);

        $this->assertSame(1, Frontend::getSiteIdForDocument($this->doc("/site1")));
        $this->assertSame(1, Frontend::getSiteIdForDocument($this->doc("/site1/x")));
        $this->assertNull(Frontend::getSiteIdForDocument($this->doc("/site10/x")));
        $this->assertNull(Frontend::getSiteIdForDocument($this->doc("/other")));

    }

    private function doc(string $path): Document
    {
        $document = $this->createMock(Document::class);
        $document->method('getRealFullPath')->willReturn($path);

        return $document;
    }
}
