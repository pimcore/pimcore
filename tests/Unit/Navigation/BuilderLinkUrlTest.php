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

namespace Pimcore\Tests\Unit\Navigation;

use Codeception\Test\Unit;
use Pimcore\Http\RequestHelper;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Link\AttributeSanitizer;
use Pimcore\Navigation\Builder;
use Pimcore\Navigation\Page\Document as DocumentPage;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;

class BuilderLinkUrlTest extends Unit
{
    protected function tearDown(): void
    {
        AttributeSanitizer::setInstance(null);
        parent::tearDown();
    }

    private function buildUri(string $direct, string $parameters, string $anchor = ''): string
    {
        $link = new Document\Link();
        $link->setId(9001);
        $link->setKey('lnk');
        $link->setPath('/');
        $link->setLinktype('direct');
        $link->setDirect($direct);
        $link->setProperty('navigation_name', 'text', 'Nav');
        $link->setProperty('navigation_parameters', 'text', $parameters);
        $link->setProperty('navigation_anchor', 'text', $anchor);

        $root = new Document\Page();
        $root->setId(9000);

        $builder = new class(new RequestHelper(new RequestStack(), new RequestContext()), StubDocumentPage::class) extends Builder {
            public ?Document\Link $child = null;

            protected function getChildren(Document $parentDocument): array
            {
                return [$this->child];
            }

            public function run(Document $root): array
            {
                return $this->buildNextLevel($root, true);
            }
        };
        $builder->child = $link;

        $pages = $builder->run($root);
        $this->assertCount(1, $pages);

        return (string) $pages[0]->getHref();
    }

    public function testStrictPolicyBlocksJavascriptInParametersWithEmptyTarget(): void
    {
        AttributeSanitizer::setInstance(AttributeSanitizer::strict());
        $this->assertSame('', $this->buildUri('', 'javascript:alert(1)'));
    }

    public function testStrictPolicyBlocksJavascriptInParametersWithBlockedTarget(): void
    {
        AttributeSanitizer::setInstance(AttributeSanitizer::strict());
        $this->assertSame('', $this->buildUri('javascript:void(0)', 'javascript:alert(1)'));
    }

    public function testStrictPolicyKeepsAllowedUrl(): void
    {
        AttributeSanitizer::setInstance(AttributeSanitizer::strict());
        $this->assertSame(
            'https://example.com/?a=1#x',
            $this->buildUri('https://example.com/', '?a=1', '#x')
        );
    }

    public function testStrictPolicyKeepsBlockedTargetEmptyWithSafeSuffix(): void
    {
        AttributeSanitizer::setInstance(AttributeSanitizer::strict());
        $this->assertSame('', $this->buildUri('javascript:void(0)', '?a=1', '#x'));
        $this->assertSame('', $this->buildUri('javascript:void(0)', '?a=1'));
        $this->assertSame('', $this->buildUri('', '', '#x'));
    }

    public function testCustomPolicyRejectedTargetStaysEmptyWithSuffix(): void
    {
        AttributeSanitizer::setInstance(new AttributeSanitizer(['mailto:']));
        $this->assertSame('', $this->buildUri('mailto:a@example.com', '?a=1'));
        $this->assertSame('', $this->buildUri('mailto:a@example.com', '?a=1', '#x'));
        $this->assertSame('', $this->buildUri('mailto:a@example.com', ''));
    }

    public function testCustomPolicyKeepsAllowedTargetWithSuffix(): void
    {
        AttributeSanitizer::setInstance(new AttributeSanitizer(['mailto:']));
        $this->assertSame(
            'https://example.com/?a=1#x',
            $this->buildUri('https://example.com/', '?a=1', '#x')
        );
    }

    public function testPermissiveDefaultKeepsOutput(): void
    {
        AttributeSanitizer::setInstance(null);
        $this->assertSame('javascript:alert(1)', $this->buildUri('', 'javascript:alert(1)'));
    }
}

/**
 * @internal
 */
class StubDocumentPage extends DocumentPage
{
    private ?Document $stubDocument = null;

    public function setDocument(Document $document): static
    {
        $this->stubDocument = $document;

        return $this;
    }

    public function getDocument(): ?Document
    {
        return $this->stubDocument;
    }
}
