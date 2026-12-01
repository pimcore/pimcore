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

namespace Pimcore\Tests\Model\Tool;

use Pimcore;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Document;
use Pimcore\Model\Site;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use Pimcore\Tool\Text;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class TextTest extends ModelTestCase
{
    private Document\Page $testingDocument;

    protected function setUp(): void
    {
        parent::setUp();

        $site1 = $this->createSite('site', 'example.com');
        $site2 = $this->createSite('site2', 'example2.com');
        $this->testingDocument = $this->createDocument('testing', $site2->getRootDocument()->getId());
    }

    protected function needsDb(): bool
    {
        return true;
    }

    protected function tearDown(): void
    {
        $this->setBackendUser(null);

        parent::tearDown();
    }

    public function testLinkIsKeptAsStoredForUserWithoutViewPermission(): void
    {
        RuntimeCache::clear();
        $this->setBackendUser($this->createBackendUser(false));

        $text = sprintf(
            'Link <a href="/stored" pimcore_id="%s" pimcore_type="document">The link</a>',
            $this->testingDocument->getId()
        );

        $this->assertSame(
            sprintf('Link <a href="#" pimcore_id="%s" pimcore_type="document">The link</a>', $this->testingDocument->getId()),
            Text::wysiwygText($text)
        );
        $keeping = Text::wysiwygTextKeepingLinks($text);
        $this->assertStringContainsString('pimcore_id="' . $this->testingDocument->getId() . '"', $keeping);
        $this->assertStringContainsString('http://example2.com/testing', $keeping);
        $this->assertStringNotContainsString('/stored', $keeping);
    }

    public function testSingleQuotedHrefIsMaskedForUserWithoutViewPermission(): void
    {
        RuntimeCache::clear();
        $this->setBackendUser($this->createBackendUser(false));

        $text = sprintf(
            "<a href='/stored' pimcore_id=\"%s\" pimcore_type=\"document\">The link</a>",
            $this->testingDocument->getId()
        );

        $this->assertSame(
            sprintf('<a href="#" pimcore_id="%s" pimcore_type="document">The link</a>', $this->testingDocument->getId()),
            Text::maskReferencesNotViewableByCurrentUser($text)
        );
    }

    public function testQuotedGreaterThanSignDoesNotEndTheTagWhenMasking(): void
    {
        RuntimeCache::clear();
        $this->setBackendUser($this->createBackendUser(false));

        $text = sprintf(
            '<a pimcore_id="%s" pimcore_type="document" title="a>b" href="/stored">The link</a>',
            $this->testingDocument->getId()
        );

        $result = (string) Text::maskReferencesNotViewableByCurrentUser($text);
        $this->assertStringNotContainsString('/stored', $result);
        $this->assertStringContainsString('href="#"', $result);
    }

    public function testLazyImageUrlsAreMaskedForUserWithoutViewPermission(): void
    {
        RuntimeCache::clear();
        $asset = TestHelper::createImageAsset('wysiwyg-lazy-');
        $this->setBackendUser($this->createBackendUser(false));

        $text = sprintf(
            '<img src="/a.png" srcset="/a.png 1x" data-src="/a.png" data-srcset="/a.png 1x" pimcore_id="%s" pimcore_type="asset">',
            $asset->getId()
        );

        $result = (string) Text::maskReferencesNotViewableByCurrentUser($text);
        $this->assertStringNotContainsString('/a.png', $result);
        $this->assertStringContainsString('pimcore_id="' . $asset->getId() . '"', $result);
    }

    public function testEditableEditmodeMasksReferenceForUserWithoutViewPermission(): void
    {
        RuntimeCache::clear();
        $this->setBackendUser($this->createBackendUser(false));

        $editable = new Document\Editable\Wysiwyg();
        $editable->setDocument($this->testingDocument);
        $editable->setDataFromResource(sprintf(
            '<p><a href="/stored" pimcore_id="%s" pimcore_type="document">The link</a></p>',
            $this->testingDocument->getId()
        ));

        $result = (string) $editable->getDataEditmode();
        $this->assertStringContainsString('href="#"', $result);
        $this->assertStringContainsString('pimcore_id="' . $this->testingDocument->getId() . '"', $result);
        $this->assertStringContainsString('pimcore_type="document"', $result);
        $this->assertStringNotContainsString('/stored', $result);
        $this->assertStringNotContainsString('example2.com', $result);
    }

    public function testImageIsKeptAsStoredForUserWithoutViewPermission(): void
    {
        RuntimeCache::clear();
        $asset = TestHelper::createImageAsset('wysiwyg-perm-');
        $this->setBackendUser($this->createBackendUser(false));

        $text = sprintf('<img src="/stored.png" pimcore_id="%s" pimcore_type="asset">', $asset->getId());

        $masked = Text::wysiwygText($text);
        $this->assertStringContainsString('pimcore_id="' . $asset->getId() . '"', $masked);
        $this->assertStringContainsString('src=""', $masked);
        $this->assertStringNotContainsString('srcset', $masked);
        $this->assertStringNotContainsString('/stored.png', $masked);
        $this->assertStringNotContainsString($asset->getKey(), $masked);
    }

    public function testLinkIsResolvedForAdminAndForUserWithViewPermission(): void
    {
        RuntimeCache::clear();
        $text = sprintf(
            '<a href="/old" pimcore_id="%s" pimcore_type="document">The link</a>',
            $this->testingDocument->getId()
        );
        $expected = sprintf(
            '<a href="http://example2.com/testing" pimcore_id="%s" pimcore_type="document">The link</a>',
            $this->testingDocument->getId()
        );

        $this->setBackendUser($this->createBackendUser(true));
        $this->assertSame($expected, Text::wysiwygText($text));

        RuntimeCache::clear();
        $this->setBackendUser($this->createBackendUser(false, $this->testingDocument));
        $this->assertSame($expected, Text::wysiwygText($text));
    }

    public function testWysiwygText(): void
    {
        RuntimeCache::clear();

        $text = sprintf(
            'Link to a document <a href="%s" pimcore_id="%s" pimcore_type="document">The link</a>',
            $this->testingDocument->getFullPath(),
            $this->testingDocument->getId()
        );
        $expected = sprintf(
            'Link to a document <a href="http://example2.com/testing" pimcore_id="%s" pimcore_type="document">The link</a>',
            $this->testingDocument->getId()
        );

        $this->assertEquals($expected, Text::wysiwygText($text));
    }

    public function testWysiwygTextWithBrokenLinkAndExtraAttributes(): void
    {
        RuntimeCache::clear();

        $unpublishedDocument = $this->createDocument('unpublished-testing', $this->testingDocument->getParentId(), false);

        $text = sprintf(
            'Link to a document <a href="/some/path" target="_blank" pimcore_id="%s" pimcore_type="document" rel="noopener">Link text</a>',
            $unpublishedDocument->getId()
        );
        $expected = 'Link to a document Link text';

        $this->assertEquals($expected, Text::wysiwygText($text));
    }

    public function testWysiwygTextWithBrokenLinkAndNestedMarkup(): void
    {
        RuntimeCache::clear();

        $unpublishedDocument = $this->createDocument('unpublished-testing-nested', $this->testingDocument->getParentId(), false);

        $text = sprintf(
            'Link to a document <a href="/some/path" target="_blank" pimcore_id="%s" pimcore_type="document" rel="noopener"><strong>Link text</strong></a>',
            $unpublishedDocument->getId()
        );
        $expected = 'Link to a document <strong>Link text</strong>';

        $this->assertEquals($expected, Text::wysiwygText($text));
    }

    public function testWysiwygTextWithBrokenLinkAndEmptyLabel(): void
    {
        RuntimeCache::clear();

        $unpublishedDocument = $this->createDocument('unpublished-testing-empty', $this->testingDocument->getParentId(), false);

        $text = sprintf(
            'Link to a document <a href="/some/path" target="_blank" pimcore_id="%s" pimcore_type="document" rel="noopener"></a>',
            $unpublishedDocument->getId()
        );
        $expected = 'Link to a document ';

        $this->assertEquals($expected, Text::wysiwygText($text));
    }

    public function testWysiwygTextKeepingLinksKeepsLinkToUnpublishedDocument(): void
    {
        RuntimeCache::clear();

        $unpublishedDocument = $this->createDocument('unpublished-testing-keep', $this->testingDocument->getParentId(), false);

        $text = sprintf(
            'Link to a document <a href="/some/path" target="_blank" pimcore_id="%s" pimcore_type="document" rel="noopener">Link text</a>',
            $unpublishedDocument->getId()
        );

        $this->assertEquals($text, Text::wysiwygTextKeepingLinks($text));
        $this->assertEquals('Link to a document Link text', Text::wysiwygText($text));
    }

    public function testWysiwygTextStillRewritesPublishedLinkWhenKeepingUnpublished(): void
    {
        RuntimeCache::clear();

        $text = sprintf(
            'Link to a document <a href="/old" pimcore_id="%s" pimcore_type="document">The link</a>',
            $this->testingDocument->getId()
        );
        $expected = sprintf(
            'Link to a document <a href="http://example2.com/testing" pimcore_id="%s" pimcore_type="document">The link</a>',
            $this->testingDocument->getId()
        );

        $this->assertEquals($expected, Text::wysiwygTextKeepingLinks($text));
    }

    public function testWysiwygTextStillRemovesLinkToDeletedElementWhenKeepingUnpublished(): void
    {
        RuntimeCache::clear();

        $text = 'Link to a document <a href="/some/path" pimcore_id="99999999" pimcore_type="document">Link text</a>';

        $this->assertEquals('Link to a document Link text', Text::wysiwygTextKeepingLinks($text));
    }

    public function testDocumentEditableEditmodeKeepsLinkToUnpublishedDocument(): void
    {
        RuntimeCache::clear();

        $unpublishedDocument = $this->createDocument('unpublished-editable', $this->testingDocument->getParentId(), false);
        $text = sprintf(
            '<a href="/some/path" pimcore_id="%s" pimcore_type="document">Link text</a>',
            $unpublishedDocument->getId()
        );

        $editable = new Document\Editable\Wysiwyg();
        $editable->setDocument($this->testingDocument);
        $editable->setDataFromResource($text);

        $this->assertEquals($text, $editable->getDataEditmode());
    }

    private function createDocument(string $key, int $parentId, bool $published = true): Document\Page
    {
        $document = new Document\Page();
        $document->setKey($key);
        $document->setPublished($published);
        $document->setParentId($parentId);
        $document->setUserOwner(1);
        $document->setUserModification(1);
        $document->setCreationDate(time());
        $document->save();

        return $document;
    }

    private function createSite(string $key, string $mainDomain): Site
    {
        $site = new Site();
        $site->setRootDocument($this->createDocument($key, 1));
        $site->setMainDomain($mainDomain);
        $site->setRootPath('/');
        $site->save();

        return $site;
    }

    private function setBackendUser(?User $user): void
    {
        $resolver = Pimcore::getContainer()->get(TokenStorageUserResolver::class);
        $storage = (new ReflectionProperty(TokenStorageUserResolver::class, 'tokenStorage'))->getValue($resolver);
        $storage->setToken($user === null ? null : new UsernamePasswordToken(new SecurityUser($user), 'pimcore_admin'));
    }

    private function createBackendUser(bool $admin, ?Document\Page $viewable = null): User
    {
        $user = new User();
        $user->setParentId(0);
        $user->setName('wysiwyg-links-' . uniqid());
        $user->setActive(true);
        $user->setAdmin($admin);
        $user->setPermissions(['documents', 'objects', 'assets']);
        if ($viewable !== null) {
            $workspace = new User\Workspace\Document();
            $workspace->setCid($viewable->getId());
            $workspace->setCpath($viewable->getRealFullPath());
            $workspace->setList(true);
            $workspace->setView(true);
            $user->setWorkspacesDocument([$workspace]);
        }
        $user->save();

        return $user;
    }
}
