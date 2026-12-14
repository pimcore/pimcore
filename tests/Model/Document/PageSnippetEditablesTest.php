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

namespace Pimcore\Tests\Model\Document;

use Pimcore\Db;
use Pimcore\Model\Document\Editable\Input;
use Pimcore\Model\Document\Page;
use Pimcore\Tests\Support\Test\ModelTestCase;

/**
 * A document that still stores an editable of a type which is not available anymore (an editable
 * that was removed, or one of a bundle that is no longer installed) must stay loadable: the
 * orphaned entry is skipped, every other editable of the document is loaded as usual.
 *
 * @group model.document.document
 */
class PageSnippetEditablesTest extends ModelTestCase
{
    private const REMOVED_TYPE = 'removededitabletype';

    public function testEditableOfAnUnavailableTypeIsSkippedWhenLoadingTheDocument(): void
    {
        $page = $this->createPageWithOrphanedEditable();

        $reloaded = Page::getById($page->getId(), ['force' => true]);
        $this->assertInstanceOf(Page::class, $reloaded);

        $editables = $reloaded->getEditables();

        $this->assertArrayHasKey('headline', $editables);
        $this->assertInstanceOf(Input::class, $editables['headline']);
        $this->assertSame('Hello', $editables['headline']->getData());
        $this->assertArrayNotHasKey('orphaned', $editables);
        $this->assertNull($reloaded->getEditable('orphaned'));
    }

    public function testDocumentWithAnEditableOfAnUnavailableTypeCanBeSavedAgain(): void
    {
        $page = $this->createPageWithOrphanedEditable();

        $reloaded = Page::getById($page->getId(), ['force' => true]);
        $this->assertInstanceOf(Page::class, $reloaded);
        $reloaded->save();

        $names = Db::get()->fetchFirstColumn(
            'SELECT name FROM documents_editables WHERE documentId = ? ORDER BY name',
            [$page->getId()]
        );

        $this->assertSame(['headline'], $names);
    }

    private function createPageWithOrphanedEditable(): Page
    {
        $page = new Page();
        $page->setKey('page-snippet-editables-' . uniqid());
        $page->setParentId(1);
        $page->setPublished(false);

        $headline = new Input();
        $headline->setName('headline');
        $headline->setDataFromEditmode('Hello');
        $page->setEditable($headline);
        $page->save();

        Db::get()->insert('documents_editables', [
            'documentId' => $page->getId(),
            'name' => 'orphaned',
            'type' => self::REMOVED_TYPE,
            'data' => 'legacy value',
        ]);

        return $page;
    }
}
