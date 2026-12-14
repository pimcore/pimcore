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

namespace Pimcore\Tests\Unit\Document;

use __PHP_Incomplete_Class;
use Pimcore\Model\Document\Editable\Input;
use Pimcore\Model\Document\Page;
use Pimcore\Tests\Support\Test\TestCase;

/**
 * A document version is a serialized document, editables included. When the class of one of its
 * editables is not available anymore (an editable that was removed, or one of a bundle that is no
 * longer installed), PHP unserializes that editable as __PHP_Incomplete_Class. Such an entry must
 * not survive in the document: saving the document calls methods on every editable.
 */
final class PageSnippetUnavailableEditableTest extends TestCase
{
    protected bool $cleanupDbInSetup = false;

    private const UNAVAILABLE_CLASS = 'Pimcore\Model\Document\Editable\NoLongerAvailableEditable';

    public function testEditablesOfAnUnavailableClassAreDroppedWhenAVersionIsUnserialized(): void
    {
        $headline = new Input();
        $headline->setName('headline');
        $headline->setDataFromEditmode('Hello');

        $legacy = new Input();
        $legacy->setName('legacy');
        $legacy->setDataFromEditmode('legacy value');

        $page = new Page();
        $page->setEditables(['headline' => $headline, 'legacy' => $legacy]);

        $restored = unserialize($this->makeSecondEditableUnavailable(serialize($page)));

        $this->assertInstanceOf(Page::class, $restored);

        $editables = $restored->getEditables();

        $this->assertSame(['headline'], array_keys($editables));
        $this->assertContainsOnlyInstancesOf(Input::class, $editables);
        $this->assertNotInstanceOf(__PHP_Incomplete_Class::class, $restored->getEditable('headline'));
        $this->assertNull($restored->getEditable('legacy'));
    }

    public function testDocumentWithoutEditablesStaysUntouchedWhenUnserialized(): void
    {
        $restored = unserialize(serialize(new Page()));

        $this->assertInstanceOf(Page::class, $restored);
    }

    /**
     * Renames the class of the second serialized editable to a class that does not exist.
     */
    private function makeSecondEditableUnavailable(string $payload): string
    {
        $needle = sprintf('O:%d:"%s"', strlen(Input::class), Input::class);
        $replacement = sprintf('O:%d:"%s"', strlen(self::UNAVAILABLE_CLASS), self::UNAVAILABLE_CLASS);

        $first = strpos($payload, $needle);
        $second = false === $first ? false : strpos($payload, $needle, $first + strlen($needle));
        $this->assertNotFalse($second, 'the serialized document must contain two editables');

        return substr($payload, 0, $second) . $replacement . substr($payload, $second + strlen($needle));
    }
}
