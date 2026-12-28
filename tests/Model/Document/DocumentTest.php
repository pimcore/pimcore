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

use Exception;
use Normalizer;
use Pimcore;
use Pimcore\Db;
use Pimcore\Db\Helper as DbHelper;
use Pimcore\Event\DocumentEvents;
use Pimcore\Event\Model\DocumentEvent;
use Pimcore\Model\Asset;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Input;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Document\Listing;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Document\Service;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use RuntimeException;

/**
 * Class DocumentTest
 *
 * @package Pimcore\Tests\Model\Document
 *
 * @group model.document.document
 */
class DocumentTest extends ModelTestCase
{
    protected ?Page $testPage = null;

    public function testCRUD(): void
    {
        // create
        $this->testPage = TestHelper::createEmptyDocumentPage();
        $this->assertInstanceOf(Page::class, $this->testPage);

        $this->reloadPage();
        $this->assertInstanceOf(Page::class, $this->testPage);

        $this->testPage->setController("App\Controller\NewsController::listingAction");
        $this->testPage->save();
        $this->reloadPage();

        $this->assertEquals("App\Controller\NewsController::listingAction", $this->testPage->getController());

        // move and rename
        $newParent = Service::createFolderByPath(uniqid());
        $newPath = $newParent->getFullPath() . '/' . $this->testPage->getKey() . '_new';

        $this->testPage->setParentId($newParent->getId());
        $this->testPage->setKey($this->testPage->getKey() . '_new');
        $this->testPage->save();
        $this->reloadPage();

        $byPath = Page::getByPath($newPath);
        $this->assertInstanceOf(Page::class, $byPath);
        $this->assertEquals($this->testPage->getId(), $byPath->getId());

        $this->assertTrue($newParent->hasChildren());

        // delete
        $this->testPage->delete();

        $this->reloadPage();
        $this->assertNull($this->testPage);

        $this->assertFalse($newParent->hasChildren());
    }

    /**
     * Parent ID of a new object cannot be 0
     */
    public function testParentIs0(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('ParentID is mandatory and can´t be null. If you want to add the element as a child to the tree´s root node, consider setting ParentID to 1.');
        $savedObject = TestHelper::createEmptyDocumentPage('', false);
        $this->assertNull($savedObject->getId());

        $savedObject->setParentId(0);
        $savedObject->save();
    }

    /**
     * Parent ID of a new object cannot be null
     */
    public function testParentIsNull(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('ParentID is mandatory and can´t be null. If you want to add the element as a child to the tree´s root node, consider setting ParentID to 1.');
        $savedObject = TestHelper::createEmptyDocumentPage('', false);
        $this->assertNull($savedObject->getId());

        $savedObject->setParentId(null);
        $savedObject->save();
    }

    /**
     * Verifies that an object with the same parent ID cannot be created.
     */
    public function testParentIdentical(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("ParentID and ID are identical, an element can't be the parent of itself in the tree.");
        $savedObject = TestHelper::createEmptyDocumentPage();
        $this->assertTrue($savedObject->getId() > 0);

        $savedObject->setParentId($savedObject->getId());
        $savedObject->save();
    }

    /**
     * Parent ID must resolve to an existing element
     *
     * @group notfound
     */
    public function testParentNotFound(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('ParentID not found.');
        $savedObject = TestHelper::createEmptyDocumentPage('', false);
        $this->assertEquals(null, $savedObject->getId());

        $savedObject->setParentId(999999);
        $savedObject->save();
    }

    /**
     * Verifies that asset PHP API version note is saved
     */
    public function testSavingVersionNotes(): void
    {
        $versionNote = ['versionNote' => 'a new version of this document'];
        $this->testPage = TestHelper::createEmptyDocumentPage();
        $this->testPage->save($versionNote);
        $this->assertEquals($this->testPage->getLatestVersion(null, true)->getNote(), $versionNote['versionNote']);
    }

    public function reloadPage(): void
    {
        $this->testPage = Page::getById($this->testPage->getId(), ['force' => true]);
    }

    public function testCacheChildren(): void
    {
        $parentDoc = TestHelper::createEmptyDocumentPage();

        $firstChildDoc = TestHelper::createEmptyDocumentPage('child1-', false); //published child
        $firstChildDoc->setParentId($parentDoc->getId());
        $firstChildDoc->save();

        $secondChildDoc = TestHelper::createEmptyDocumentPage('child2-', false, false);  //unpublished child
        $secondChildDoc->setParentId($parentDoc->getId());
        $secondChildDoc->setPublished(false);
        $secondChildDoc->save();

        $this->assertTrue($parentDoc->hasChildren(), 'Expected parent doc has children');

        $publishedChildren = $parentDoc->getChildren();
        $this->assertEquals(1, count($publishedChildren), 'Expected 1 child');

        $children = $parentDoc->getChildren(true);
        $this->assertEquals(2, count($children), 'Expected 2 children');
    }

    public function testCacheSiblings(): void
    {
        $parentDoc = TestHelper::createEmptyDocumentPage();

        $firstChildDoc = TestHelper::createEmptyDocumentPage('child1-', false); //published child
        $firstChildDoc->setParentId($parentDoc->getId());
        $firstChildDoc->save();

        $secondChildDoc = TestHelper::createEmptyDocumentPage('child2-', false, false);  //unpublished child
        $secondChildDoc->setParentId($parentDoc->getId());
        $secondChildDoc->setPublished(false);
        $secondChildDoc->save();

        $this->assertEquals(0, $firstChildDoc->getSiblings()->count(), 'Expected no sibling');

        $this->assertEquals(1, $firstChildDoc->getSiblings(true)->count(), 'Expected 1 sibling');
    }

    /**
     * Verifies that a document can be saved with custom modification date.
     *
     */
    public function testCustomModificationDate(): void
    {
        $customDateTime = new \Carbon\Carbon();
        $customDateTime = $customDateTime->subHour();

        $document = TestHelper::createEmptyDocumentPage();

        //custom modification date
        $document->setModificationDate($customDateTime->getTimestamp());
        $document->save();
        $this->assertEquals($customDateTime->getTimestamp(), $document->getModificationDate(), 'Expected custom modification date');

        //auto generated modification date
        $currentTime = time();
        $document = \Pimcore\Model\Document::getById($document->getId(), ['force' => true]);
        $document->save();
        $this->assertGreaterThanOrEqual($currentTime, $document->getModificationDate(), 'Expected auto assigned modification date');
    }

    /**
     * Verifies that a document can be saved with custom user modification id.
     *
     */
    public function testCustomUserModification(): void
    {
        $userId = 101;
        $document = TestHelper::createEmptyDocumentPage();

        //custom user modification
        $document->setUserModification($userId);
        $document->save();
        $this->assertEquals($userId, $document->getUserModification(), 'Expected custom user modification id');

        //auto generated user modification
        $document = \Pimcore\Model\Document::getById($document->getId(), ['force' => true]);
        $document->save();
        $this->assertEquals(0, $document->getUserModification(), 'Expected auto assigned user modification id');
    }

    public function testEmail(): void
    {
        /** @var Email $emailDocument */
        $emailDocument = TestHelper::createEmptyDocument('', true, true, '\\Pimcore\\Model\\Document\\Email');
        $subject = 'mysubject' . uniqid();
        $to = 'john' . uniqid(). '@doe.com';
        $cc = 'john' . uniqid(). '@doe.com';
        $bcc = 'john' . uniqid(). '@doe.com';
        $from = 'jane' . uniqid() . '@doe.com';
        $replyTo = 'jane' . uniqid() . '@doe.com';

        $emailDocument->setSubject($subject);
        $emailDocument->setTo($to);
        $emailDocument->setCc($cc);
        $emailDocument->setBcc($bcc);
        $emailDocument->setFrom($from);
        $emailDocument->setReplyTo($replyTo);

        $emailDocument->save();
        $emailDocument = Email::getById($emailDocument->getId(), ['force' => true]);

        $this->assertEquals($subject, $emailDocument->getSubject());
        $this->assertEquals($to, $emailDocument->getTo());
        $this->assertEquals($cc, $emailDocument->getCc());
        $this->assertEquals($bcc, $emailDocument->getBcc());
        $this->assertEquals($from, $emailDocument->getFrom());
        $this->assertEquals($replyTo, $emailDocument->getReplyTo());
    }

    public function testInheritance(): void
    {
        $this->testPage = TestHelper::createEmptyDocumentPage();
        $this->assertInstanceOf(Page::class, $this->testPage);

        $inputEditable = new Input();
        $inputEditable->setName('headline');
        $inputEditable->setDataFromResource('test');
        $this->testPage->setEditable($inputEditable);
        $this->testPage->save();
        $this->reloadPage();

        $inputEditableAfterSave = $this->testPage->getEditable('headline');
        $this->assertEquals('test', $inputEditableAfterSave->getValue());

        // create sibling
        $sibling = TestHelper::createEmptyDocumentPage();
        $this->assertInstanceOf(Page::class, $sibling);
        $siblingEditable = $sibling->getEditable('headline');
        $this->assertNull($siblingEditable);

        // transform to child
        $sibling->setParentId($this->testPage->getId());
        $sibling->save();
        $child = Page::getById($sibling->getId(), ['force' => true]);
        // editable should still be null as no main document is set

        $childEditable = $child->getEditable('headline');
        $this->assertNull($childEditable);

        // set main document
        $child->setContentMainDocumentId($this->testPage->getId(), true);
        $child->save();
        $child = Page::getById($child->getId(), ['force' => true]);

        // now the value should get inherited
        $childEditable = $child->getEditable('headline');
        $this->assertEquals('test', $childEditable->getValue());

        // Don't set the main document if the document is already a part of the main document chain
        $testFirstPage = TestHelper::createEmptyDocumentPage();
        $testSecondPage = TestHelper::createEmptyDocumentPage();
        $testFirstPage->setContentMainDocumentId($testSecondPage->getId(), true);
        $testFirstPage->setPublished(true);
        $testFirstPage->save();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('This document is already part of the main document chain, please choose a different one.');
        $testSecondPage->setContentMainDocumentId($testFirstPage->getId(), true);
    }

    public function testLink(): void
    {
        $target = TestHelper::createImageAsset();

        /** @var Link $linkDocument */
        $linkDocument = TestHelper::createEmptyDocument('', true, true, '\\Pimcore\\Model\\Document\\Link');
        $linkDocument->setInternalType('asset');
        $linkDocument->setInternal($target->getId());
        $linkDocument->setLinktype('internal');
        $linkDocument->save();

        $linkDocument = Link::getById($linkDocument->getId());
        $newTarget = $linkDocument->getElement();
        $this->assertEquals($target->getId(), $newTarget->getId());
    }

    /**
     * A link loaded from the database holds its target element; clearing the target must forget it.
     *
     * @dataProvider clearLinkTargetProvider
     */
    public function testLinkClearedTargetIsForgotten(bool $clearId, bool $clearType): void
    {
        $target = TestHelper::createEmptyDocumentPage();
        $linkDocument = $this->createInternalLink('document', $target->getId());

        $this->assertEquals($target->getId(), $linkDocument->getElement()?->getId());

        if ($clearType) {
            $linkDocument->setInternalType(null);
        }
        if ($clearId) {
            $linkDocument->setInternal(null);
        }

        $this->assertNull($linkDocument->getElement()?->getId());
        $this->assertSame('', $linkDocument->getHref());
        $this->assertNotContains(null, array_column($linkDocument->resolveDependencies(), 'type'));

        $linkDocument->save();

        $requires = Link::getById($linkDocument->getId(), ['force' => true])->getDependencies()->getRequires();
        $this->assertNotContains($target->getId(), array_column($requires, 'id'));
    }

    public static function clearLinkTargetProvider(): array
    {
        return [
            'id and type' => [true, true],
            'id only' => [true, false],
            'type only' => [false, true],
        ];
    }

    public function testLinkTargetFollowsTypeSetAfterId(): void
    {
        $asset = TestHelper::createImageAsset();
        $linkDocument = $this->createInternalLink('asset', $asset->getId());

        $this->assertSame($asset->getId(), $linkDocument->getElement()?->getId());

        // id 1 exists as an asset and as a document, so the old type would load the wrong element
        $linkDocument->setInternal(1);
        $linkDocument->setInternalType('document');

        $element = $linkDocument->getElement();
        $this->assertSame('document', $element === null ? null : ElementService::getElementType($element));
        $this->assertSame(1, $element->getId());
    }

    private function createInternalLink(string $type, int $targetId): Link
    {
        /** @var Link $linkDocument */
        $linkDocument = TestHelper::createEmptyDocument('', true, true, '\\Pimcore\\Model\\Document\\Link');
        $linkDocument->setLinktype('internal');
        $linkDocument->setInternalType($type);
        $linkDocument->setInternal($targetId);
        $linkDocument->save();

        return Link::getById($linkDocument->getId(), ['force' => true]);
    }

    public function testLinkItself(): void
    {
        /** @var Link $linkDocument */
        $linkDocument = TestHelper::createEmptyDocument('', true, true, '\\Pimcore\\Model\\Document\\Link');
        $linkDocument->setInternalType('document');
        $linkDocument->setInternal(1);
        $linkDocument->setLinktype('internal');
        $linkDocument->save();

        $this->assertEquals(1, $linkDocument->getInternal());

        //Set the same internal target id as itself
        codecept_debug('[WARNING] Testing document/link circular reference, if it is not progressing from here, please stop the tests and fix the code');
        $linkDocument->setInternal($linkDocument->getId());
        $linkDocument->save();

        $linkDocument = Link::getById($linkDocument->getId());

        // when trying to set the target id as itself, it silently logs and saves internal ID as NULL
        $this->assertNull($linkDocument->getInternal());
    }

    public function testSetGetChildren(): void
    {
        $parentDoc = TestHelper::createEmptyDocumentPage();

        $childDoc = TestHelper::createEmptyDocumentPage('child1-', false);
        $listing = new Listing();
        $listing->setData([$childDoc]);
        $parentDoc->setChildren($listing);

        $this->assertSame($parentDoc->getChildren()->getDocuments()[0], $childDoc);
    }

    public function testDocumentSerialization(): void
    {
        $document = TestHelper::createEmptyDocumentPage('some-prefix', true, false);

        $input = new Input();
        $input->setName('testinput');
        $input->setDataFromEditmode('foo');

        $document->setEditable($input);

        $session = $this->buildSession();
        ElementService::saveElementToSession($document, $session->getId());
        $loadedDocument = Service::getElementFromSession('document', $document->getId(), $session->getId());

        $this->assertEquals(count($document->getEditables()), count($loadedDocument->getEditables()));
    }

    /**
     * Regression test: Document::getByPath() must resolve a document whose key is stored
     * precomposed (NFC) when the caller supplies a decomposed (NFD) lookup path - e.g. a
     * browser's webkitdirectory/File System Access API on macOS - by falling back to the
     * NFC-normalized path once the exact-path lookup misses. Document's getByPath() has its
     * own pretty-URL and runtime-cache handling on top of the shared Element\Service fallback,
     * so it needs its own coverage rather than relying on the Asset regression tests alone.
     *
     * @see \Pimcore\Model\Element\Service::getByPathWithNfcFallback()
     */
    public function testGetByPathFallsBackToNfcForNfdLookupPath(): void
    {
        $nfcKey = Normalizer::normalize('nfc-café-' . uniqid(), Normalizer::FORM_C);

        $folder = new Document\Folder();
        $folder->setParentId(1);
        $folder->setKey($nfcKey);
        $folder->save();

        $nfdLookupPath = Normalizer::normalize($folder->getFullPath(), Normalizer::FORM_D);
        $this->assertNotSame(
            $folder->getFullPath(),
            $nfdLookupPath,
            'Test fixture setup issue: NFD and NFC forms should differ in bytes.'
        );

        $found = Document::getByPath($nfdLookupPath, ['force' => true]);

        $this->assertInstanceOf(Document::class, $found);
        $this->assertSame($folder->getId(), $found->getId());
    }

    /**
     * Regression test: a document resolved via the NFC fallback must be cached (for the
     * unforced RuntimeCache read path) under its own resolved real path, not under the raw
     * (NFD) lookup path that was used to find it. Document invalidation (e.g. delete()) only
     * clears the cache entry for the document's real path - caching an extra entry under the
     * raw lookup path would create a stale alias that a later unforced lookup by that same
     * path could return even after the document is deleted.
     *
     * @see \Pimcore\Model\Element\Service::getByPathWithNfcFallback()
     */
    public function testGetByPathDoesNotCacheStaleAliasForNfcFallbackLookupPath(): void
    {
        $nfcKey = Normalizer::normalize('nfc-café-' . uniqid(), Normalizer::FORM_C);

        $folder = new Document\Folder();
        $folder->setParentId(1);
        $folder->setKey($nfcKey);
        $folder->save();

        $nfdLookupPath = Normalizer::normalize($folder->getFullPath(), Normalizer::FORM_D);
        $this->assertNotSame(
            $folder->getFullPath(),
            $nfdLookupPath,
            'Test fixture setup issue: NFD and NFC forms should differ in bytes.'
        );

        // unforced, so this populates the RuntimeCache path-cache entry under whatever key
        // getByPath() decides to use
        $found = Document::getByPath($nfdLookupPath);
        $this->assertInstanceOf(Document::class, $found);
        $this->assertSame($folder->getId(), $found->getId());

        $folder->delete();

        $foundAfterDelete = Document::getByPath($nfdLookupPath);
        $this->assertNull(
            $foundAfterDelete,
            'A deleted document must not still be resolvable through a stale cache entry keyed by the raw NFD lookup path.'
        );
    }

    /**
     * Regression test: for a mixed hierarchy (legacy NFD-stored ancestor, freshly created
     * NFC-stored descendant), the fully-normalized candidate tried first does not match the
     * real path (it incorrectly also rewrites the still-NFD ancestor segment) - but
     * Document\Dao::getByPath() would additionally treat a miss as a potential pretty URL, so
     * if an unrelated page's pretty URL happens to equal that non-matching candidate string,
     * the fallback must not resolve to that unrelated page instead of continuing to the later
     * candidate that actually identifies the requested document.
     *
     * @see \Pimcore\Model\Document\Dao::getByExactPath()
     */
    public function testGetByPathDoesNotResolveToUnrelatedPageViaCandidatePrettyUrlCollision(): void
    {
        $legacyNfcKey = Normalizer::normalize('legacy-café-' . uniqid(), Normalizer::FORM_C);
        $legacyNfdKey = Normalizer::normalize($legacyNfcKey, Normalizer::FORM_D);
        $this->assertNotSame(
            $legacyNfcKey,
            $legacyNfdKey,
            'Test fixture setup issue: NFD and NFC forms should differ in bytes.'
        );

        // simulate a legacy pre-#19242 ancestor whose key is stored in decomposed (NFD) form
        $legacyFolder = new Document\Folder();
        $legacyFolder->setParentId(1);
        $legacyFolder->setKey($legacyNfcKey);
        $legacyFolder->save();
        $db = Db::get();
        $db->update('documents', DbHelper::quoteDataIdentifiers($db, ['key' => $legacyNfdKey]), ['id' => $legacyFolder->getId()]);

        // the freshly created target document, stored NFC, below the legacy ancestor
        $targetDoc = new Page();
        $targetDoc->setParentId($legacyFolder->getId());
        $targetDoc->setKey(Normalizer::normalize('target-café-' . uniqid(), Normalizer::FORM_C));
        $targetDoc->setUserOwner(1);
        $targetDoc->setUserModification(1);
        $targetDoc->setCreationDate(time());
        $targetDoc->save();

        // what a browser submits: every accented segment in NFD, regardless of which segments
        // are legacy and which are freshly created
        $nfdLookupPath = Normalizer::normalize($targetDoc->getRealFullPath(), Normalizer::FORM_D);
        $fullyNormalizedCandidate = Normalizer::normalize($nfdLookupPath, Normalizer::FORM_C);
        $this->assertNotSame(
            $targetDoc->getRealFullPath(),
            $fullyNormalizedCandidate,
            'Test fixture setup issue: the fully normalized candidate must differ from the real stored path (it must also rewrite the legacy segment).'
        );

        // an unrelated page whose pretty URL happens to collide with that non-matching candidate
        $decoyDoc = new Page();
        $decoyDoc->setParentId(1);
        $decoyDoc->setKey('decoy-' . uniqid());
        $decoyDoc->setUserOwner(1);
        $decoyDoc->setUserModification(1);
        $decoyDoc->setCreationDate(time());
        $decoyDoc->setPrettyUrl($fullyNormalizedCandidate);
        $decoyDoc->save();

        $found = Document::getByPath($nfdLookupPath, ['force' => true]);

        $this->assertInstanceOf(Document::class, $found);
        $this->assertSame(
            $targetDoc->getId(),
            $found->getId(),
            'The requested document must be resolved via the exact-path candidate, not an unrelated page whose pretty URL coincidentally matches a non-matching candidate.'
        );
    }

    /**
     * Regression test: Document::getByPath() must still resolve a document whose key is
     * stored in decomposed (NFD) Unicode form - e.g. created before document keys were
     * normalized to NFC on write - via an exact-path lookup using that very same NFD path.
     *
     * The model API can no longer persist such a key directly: Document::save() rejects it
     * via Service::isValidKey(), which always normalizes to NFC before comparing (#19242).
     * So the legacy row is created via a valid NFC key first, then rewritten to NFD directly
     * in the database - bypassing model validation - to simulate a pre-#19242 row.
     *
     * @see \Pimcore\Model\Element\Service::correctPath()
     */
    public function testGetByPathResolvesLegacyNfdStoredKeyByExactMatch(): void
    {
        $nfcKey = Normalizer::normalize('nfd-café-' . uniqid(), Normalizer::FORM_C);
        $nfdKey = Normalizer::normalize($nfcKey, Normalizer::FORM_D);
        $this->assertNotSame(
            $nfcKey,
            $nfdKey,
            'Test fixture setup issue: NFD and NFC forms should differ in bytes.'
        );

        $folder = new Document\Folder();
        $folder->setParentId(1);
        $folder->setKey($nfcKey);
        $folder->save();

        $lookupPath = $folder->getRealPath() . $nfdKey;

        $db = Db::get();
        $db->update('documents', DbHelper::quoteDataIdentifiers($db, ['key' => $nfdKey]), ['id' => $folder->getId()]);

        $found = Document::getByPath($lookupPath, ['force' => true]);

        $this->assertInstanceOf(Document::class, $found);
        $this->assertSame($folder->getId(), $found->getId());
    }

    /**
     * Regression test: Document\Service::pathExists() must agree with Document::getByPath() on
     * whether a path resolves. Without routing pathExists() through the same NFC fallback,
     * a caller could see pathExists() return false for the very same NFD lookup path that
     * getByPath() successfully resolves, and incorrectly treat an existing document as absent.
     *
     * @see \Pimcore\Model\Element\Service::getByPathWithNfcFallback()
     */
    public function testPathExistsAgreesWithGetByPathForNfdLookupPath(): void
    {
        $nfcKey = Normalizer::normalize('nfc-café-' . uniqid(), Normalizer::FORM_C);

        $folder = new Document\Folder();
        $folder->setParentId(1);
        $folder->setKey($nfcKey);
        $folder->save();

        $nfdLookupPath = Normalizer::normalize($folder->getFullPath(), Normalizer::FORM_D);
        $this->assertNotSame(
            $folder->getFullPath(),
            $nfdLookupPath,
            'Test fixture setup issue: NFD and NFC forms should differ in bytes.'
        );

        $this->assertTrue(
            Service::pathExists($nfdLookupPath),
            'pathExists() must return true for the same NFD path that getByPath() resolves.'
        );
    }

    /**
     * Regression test: deleting a document shows unpublished documents while it deletes the children. A failed
     * child delete must restore the hide unpublished flag, otherwise frontend requests in the same process
     * would show unpublished documents afterwards.
     */
    public function testFailedChildDeleteRestoresHideUnpublished(): void
    {
        $parent = TestHelper::createEmptyDocumentPage();
        $child = TestHelper::createEmptyDocumentPage('', false);
        $child->setParentId($parent->getId());
        $child->save();

        $listener = static function (DocumentEvent $event) use ($child): void {
            if ($event->getDocument()->getId() === $child->getId()) {
                throw new RuntimeException('child delete failed');
            }
        };
        Pimcore::getEventDispatcher()->addListener(DocumentEvents::PRE_DELETE, $listener);
        $originalHideUnpublished = Document::doHideUnpublished();
        Document::setHideUnpublished(true);

        try {
            $parent->delete();
            $this->fail('Deleting the parent must fail when a child cannot be deleted.');
        } catch (RuntimeException $e) {
            $this->assertSame('child delete failed', $e->getMessage());
        } finally {
            $hideUnpublished = Document::doHideUnpublished();
            Document::setHideUnpublished($originalHideUnpublished);
            Pimcore::getEventDispatcher()->removeListener(DocumentEvents::PRE_DELETE, $listener);
        }

        $this->assertTrue($hideUnpublished);
    }
}
