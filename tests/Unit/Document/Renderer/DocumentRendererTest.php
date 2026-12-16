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

namespace Pimcore\Tests\Unit\Document\Renderer;

use LogicException;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Document\Renderer\DocumentRenderer;
use Pimcore\Http\RequestHelper;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Site;
use Pimcore\Routing\Dynamic\DocumentRouteHandler;
use Pimcore\Templating\Renderer\ActionRenderer;
use Pimcore\Tests\Support\Test\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Fragment\FragmentRendererInterface;

class DocumentRendererTest extends TestCase
{
    private const SITE_ID = 5;

    /** @var array<int|null> id of the current site while the page was rendered */
    private array $sitesDuringRendering = [];

    protected function setUp(): void
    {
        parent::setUp();

        RuntimeCache::clear();
        Site::setCurrentSite(null);

        RuntimeCache::set('sites_path_mapping', ['/site' => self::SITE_ID]);
        $site = new Site();
        $site->setId(self::SITE_ID);
        $site->setRootPath('/site');
        $site->setMainDomain('site.example');
        RuntimeCache::set('site_id_' . self::SITE_ID, $site);
    }

    protected function tearDown(): void
    {
        Site::setCurrentSite(null);
        RuntimeCache::clear();

        parent::tearDown();
    }

    public function testRenderingOutsideOfARequestDoesNotLeaveTheSiteOfThePageCurrent(): void
    {
        $this->createRenderer()->render($this->createPage(), ['_route' => 'document_1']);

        $this->assertSame([self::SITE_ID], $this->sitesDuringRendering);
        $this->assertFalse(Site::isSiteRequest());
    }

    public function testRenderingOutsideOfARequestRestoresThePreviousSiteWhenRenderingFails(): void
    {
        $previousSite = new Site();
        $previousSite->setId(9);
        Site::setCurrentSite($previousSite);

        try {
            $this->createRenderer(new RuntimeException('Rendering failed'))
                ->render($this->createPage(), ['_route' => 'document_1']);
            $this->fail('Expected the rendering to fail');
        } catch (RuntimeException $exception) {
            $this->assertSame('Rendering failed', $exception->getMessage());
        }

        $this->assertSame([self::SITE_ID], $this->sitesDuringRendering);
        $this->assertSame($previousSite, Site::getCurrentSite());
    }

    private function createRenderer(?RuntimeException $renderingFailure = null): DocumentRenderer
    {
        $requestHelper = $this->createStub(RequestHelper::class);
        $requestHelper->method('getCurrentRequest')->willThrowException(new LogicException('A Request must be available.'));
        $requestHelper->method('createRequestWithContext')->willReturn(Request::create('/en/page'));

        $fragmentRenderer = $this->createStub(FragmentRendererInterface::class);
        $fragmentRenderer->method('render')->willReturnCallback(function () use ($renderingFailure): Response {
            $this->sitesDuringRendering[] = Site::isSiteRequest() ? Site::getCurrentSite()->getId() : null;

            if ($renderingFailure) {
                throw $renderingFailure;
            }

            return new Response('content');
        });

        return new DocumentRenderer(
            $requestHelper,
            $this->createStub(ActionRenderer::class),
            $fragmentRenderer,
            (new ReflectionClass(DocumentRouteHandler::class))->newInstanceWithoutConstructor(),
            new EventDispatcher(),
            $this->createStub(LocaleServiceInterface::class)
        );
    }

    private function createPage(): Page
    {
        $page = $this->createStub(Page::class);
        $page->method('getFullPath')->willReturn('/site/en/page');
        $page->method('getRealFullPath')->willReturn('/site/en/page');

        return $page;
    }
}
