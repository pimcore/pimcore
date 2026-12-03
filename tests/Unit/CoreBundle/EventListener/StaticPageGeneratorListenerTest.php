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

namespace Pimcore\Tests\Unit\CoreBundle\EventListener;

use Pimcore\Bundle\CoreBundle\EventListener\Frontend\StaticPageGeneratorListener;
use Pimcore\Cache\FullPage\SessionStatus;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Config;
use Pimcore\Config as PimcoreConfig;
use Pimcore\Document\StaticPageGenerator;
use Pimcore\Http\Request\Resolver\DocumentResolver;
use Pimcore\Http\Request\Resolver\PimcoreContextResolver;
use Pimcore\Http\Request\Resolver\StaticPageResolver;
use Pimcore\Http\RequestHelper;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Site;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tool\Storage;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class StaticPageGeneratorListenerTest extends TestCase
{
    protected function needsDb(): bool
    {
        return true;
    }

    protected function tearDown(): void
    {
        $this->setCurrentSite(null);

        parent::tearDown();
    }

    private function setCurrentSite(?Site $site): void
    {
        (new ReflectionProperty(Site::class, 'currentSite'))->setValue(null, $site);
    }

    private function enterSite(string $rootPath, ?int $id = null): void
    {
        $rootDocument = $this->createMock(Page::class);
        $rootDocument->method('getKey')->willReturn(basename($rootPath));

        $site = new Site();
        $site->setRootDocument($rootDocument);
        $site->setRootPath($rootPath);
        if ($id !== null) {
            $site->setId($id);
        }
        $this->setCurrentSite($site);
    }

    private function makePage(string $realFullPath, ?string $prettyUrl = null): Page
    {
        $page = $this->createMock(Page::class);
        $page->method('getRealFullPath')->willReturn($realFullPath);
        $page->method('getPrettyUrl')->willReturn($prettyUrl);
        $page->method('getStaticGeneratorEnabled')->willReturn(true);

        return $page;
    }

    /**
     * @return array{0: StaticPageGeneratorListener, 1: StaticPageGenerator&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function makeListener(?Page $document, bool $sessionInUse = false): array
    {
        $staticPageGenerator = $this->createMock(StaticPageGenerator::class);

        $documentResolver = $this->createMock(DocumentResolver::class);
        $documentResolver->method('getDocument')->willReturn($document);

        $requestHelper = $this->createMock(RequestHelper::class);
        $requestHelper->method('isFrontendRequestByAdmin')->willReturn(false);

        $sessionStatus = $this->createMock(SessionStatus::class);
        $sessionStatus->method('isDisabledBySession')->willReturn($sessionInUse);

        $listener = new StaticPageGeneratorListener(
            $staticPageGenerator,
            $documentResolver,
            $requestHelper,
            new Config(),
            $sessionStatus
        );

        $pimcoreContextResolver = $this->createMock(PimcoreContextResolver::class);
        $pimcoreContextResolver->method('matchesPimcoreContext')->willReturn(true);
        $listener->setPimcoreContextResolver($pimcoreContextResolver);

        $staticPageResolver = $this->createMock(StaticPageResolver::class);
        $staticPageResolver->method('hasStaticPageContext')->willReturn(false);
        $listener->setStaticPageResolver($staticPageResolver);

        return [$listener, $staticPageGenerator];
    }

    private function dispatchResponse(StaticPageGeneratorListener $listener, Request $request, Response $response): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener->onKernelResponse($event);
    }

    public function testGeneratesStaticPageWhenRequestPathMatchesResolvedDocument(): void
    {
        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->once())
            ->method('generate')
            ->with($document, ['response' => 'body']);

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testGeneratesStaticPageWhenRequestPathMatchesDocumentPrettyUrl(): void
    {
        $document = $this->makePage('/en/products-real-path', '/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->once())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenResolvedDocumentIsAFallbackAncestorOfTheRequestPath(): void
    {
        // DocumentFallbackListener resolves an unmatched sub-path (e.g. /products/foo) to the
        // nearest ancestor document (/products). The response rendered for the sub-path must
        // not be persisted under the ancestor's cache key.
        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products/foo', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenResponseStatusIsNotOk(): void
    {
        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('not found', 404));
    }

    public function testSkipsGenerationWhenRequestHasAQueryString(): void
    {
        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products?q=x', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenDocumentHasStaticGeneratorDisabled(): void
    {
        $document = $this->createMock(Page::class);
        $document->method('getRealFullPath')->willReturn('/products');
        $document->method('getPrettyUrl')->willReturn(null);
        $document->method('getStaticGeneratorEnabled')->willReturn(false);

        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testGeneratesStaticPageForSiteRelativePrettyUrlInsideASite(): void
    {
        // Pretty URLs are site-relative and routed against the original request path
        // (DocumentRouteHandler::matchRequest), so they must not be compared with the
        // site-root-prefixed path.
        $this->enterSite('/site');

        $document = $this->makePage('/site/en/products-real-path', '/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->once())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testGeneratesStaticPageForRealPathInsideASite(): void
    {
        $this->enterSite('/site');

        $document = $this->makePage('/site/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->once())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenSiteRelativeRealPathIsComparedWithoutSiteRoot(): void
    {
        // Inside a site, /products addresses /site/products, not a document at /products.
        $this->enterSite('/site');

        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testGeneratesStaticPageForNestedSiteRootDocument(): void
    {
        // the site root document is not necessarily a top-level document
        $this->enterSite('/sites/de');

        $document = $this->makePage('/sites/de');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->once())->method('generate');

        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenSessionIsInUse(): void
    {
        // a response rendered for a request with session data may be personalized and
        // must not be persisted as the static page served to everyone
        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document, true);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenPlusInRequestPathOnlyMatchesAPrettyUrlWithASpace(): void
    {
        // routing decodes the path with rawurldecode(), so /foo+bar is not the page /foo bar
        $document = $this->makePage('/en/foo-real-path', '/foo bar');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/foo+bar', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testGeneratesStaticPageForDocumentPathContainingAPlus(): void
    {
        $document = $this->makePage('/foo+bar');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->once())->method('generate');

        $request = Request::create('/foo+bar', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenRequestHasAnAuthorizationHeader(): void
    {
        // stateless authentication (Basic/Bearer) carries no session but may still render user-specific content
        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], [
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_AUTHORIZATION' => 'Bearer token',
        ]);
        $this->dispatchResponse($listener, $request, new Response('body', 200));
    }

    public function testSkipsGenerationWhenResponseIsMarkedNoStore(): void
    {
        $document = $this->makePage('/products');
        [$listener, $staticPageGenerator] = $this->makeListener($document);

        $staticPageGenerator->expects($this->never())->method('generate');

        $request = Request::create('/products', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->dispatchResponse($listener, $request, new Response('body', 200, ['Cache-Control' => 'no-store']));
    }

    /**
     * @param list<string> $files
     * @param array<string, int> $siteMapping
     */
    private function lookupResponse(array $files, string $requestPath, array $siteMapping = ['/site1' => 1], bool $useMainDomain = false): ?Response
    {
        $configProperty = new ReflectionProperty(PimcoreConfig::class, 'systemConfig');
        $previousConfig = $configProperty->getValue();
        $configProperty->setValue(null, ['documents' => [
            'static_page_router' => ['enabled' => true, 'route_pattern' => null],
            'static_page_generator' => ['use_main_domain' => $useMainDomain],
        ]]);
        RuntimeCache::set('sites_path_mapping', $siteMapping);

        $storage = Storage::get('document_static');

        try {
            foreach ($files as $file) {
                $storage->write($file, 'cached:' . $file);
            }

            [$listener] = $this->makeListener(null);
            $request = Request::create($requestPath, 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
            $event = new RequestEvent(
                $this->createMock(HttpKernelInterface::class),
                $request,
                HttpKernelInterface::MAIN_REQUEST
            );
            $listener->onKernelRequest($event);

            return $event->getResponse();
        } finally {
            foreach ($files as $file) {
                if ($storage->fileExists($file)) {
                    $storage->delete($file);
                }
            }
            $configProperty->setValue(null, $previousConfig);
            RuntimeCache::clear();
        }
    }

    public function testMainDomainDoesNotServeCachedPageInsideSiteRoot(): void
    {
        $this->assertNull($this->lookupResponse(['/site1/child.html'], '/site1/child'));
    }

    public function testMainDomainDoesNotServeCachedSitePrettyUrlEntry(): void
    {
        $this->assertNull($this->lookupResponse(['/%site_1/my-pretty-url.html'], '/%25site_1/my-pretty-url'));
    }

    public function testMainDomainStillServesCachedMainSitePage(): void
    {
        $response = $this->lookupResponse(['/en/page.html'], '/en/page');
        $this->assertNotNull($response);
        $this->assertSame('cached:/en/page.html', $response->getContent());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dotSegmentPaths(): array
    {
        return [
            'dot segment' => ['/./en/page'],
            'parent segment' => ['/a/../en/page'],
            'encoded parent segment' => ['/a/..%2Fen/page'],
            'encoded dot segment' => ['/%2e/en/page'],
        ];
    }

    /**
     * @dataProvider dotSegmentPaths
     */
    public function testPathsWithDotSegmentsAreNotServedFromStorage(string $path): void
    {
        $this->assertNull($this->lookupResponse(['/en/page.html'], $path));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeCharacterPaths(): array
    {
        return [
            'encoded backslash' => ['/en%5Cpage'],
            'encoded backslash before segment' => ['/%5Cen/page'],
            'encoded nul byte' => ['/en%00/page'],
            'encoded nul byte suffix' => ['/en/page%00'],
        ];
    }

    /**
     * @dataProvider unsafeCharacterPaths
     */
    public function testPathsWithBackslashOrNulByteAreNotServedFromStorage(string $path): void
    {
        $this->assertNull($this->lookupResponse(['/en/page.html'], $path));

        $this->enterSite('/site1');
        $this->assertNull($this->lookupResponse(['/site1/en/page.html'], $path));
    }

    public function testSiteRequestStillServesCachedPageOfItsOwnSite(): void
    {
        $this->enterSite('/site1');
        $response = $this->lookupResponse(['/site1/child.html'], '/child');
        $this->assertNotNull($response);
        $this->assertSame('cached:/site1/child.html', $response->getContent());
    }

    public function testSiteRequestServesCachedPrettyUrlPageStoredUnderSiteSpecificPath(): void
    {
        $this->enterSite('/site1', 1);
        $response = $this->lookupResponse(['/%site_1/products.html'], '/products');
        $this->assertNotNull($response);
        $this->assertSame('cached:/%site_1/products.html', $response->getContent());
    }

    public function testSiteRequestServesCachedPrettyUrlPageStoredUnderSiteMainDomain(): void
    {
        $this->enterSite('/site1', 1);
        Site::getCurrentSite()->setMainDomain('site-a.example');
        $response = $this->lookupResponse(['/site-a.example/products.html'], '/products', ['/site1' => 1], true);
        $this->assertNotNull($response);
        $this->assertSame('cached:/site-a.example/products.html', $response->getContent());
    }

    public function testSiteRequestWithoutMainDomainServesPrettyUrlPageStoredUnderSystemDomain(): void
    {
        RuntimeCache::set('pimcore_system_settings_config', ['general' => ['domain' => 'main.example']]);
        $this->enterSite('/site1', 1);

        try {
            $response = $this->lookupResponse(['/main.example/products.html'], '/products', ['/site1' => 1], true);
            $this->assertNotNull($response);
            $this->assertSame('cached:/main.example/products.html', $response->getContent());
        } finally {
            RuntimeCache::getInstance()->offsetUnset('pimcore_system_settings_config');
        }
    }

    public function testSiteRequestDoesNotServePrettyUrlPageOfAnotherSite(): void
    {
        $this->enterSite('/site1', 1);
        $this->assertNull(
            $this->lookupResponse(['/%site_2/products.html'], '/products', ['/site1' => 1, '/site2' => 2])
        );
    }

    public function testNestedSiteRootRequestIsNotAnsweredFromBareKeyEntry(): void
    {
        $this->enterSite('/sites/de');
        $this->assertNull($this->lookupResponse(['/de.html'], '/'));
    }

    public function testNestedSiteRootRequestIsAnsweredFromFullRootPathEntry(): void
    {
        $this->enterSite('/sites/de');
        $response = $this->lookupResponse(['/de.html', '/sites/de.html'], '/');
        $this->assertNotNull($response);
        $this->assertSame('cached:/sites/de.html', $response->getContent());
    }

    public function testParentSiteRequestIsNotAnsweredFromNestedSitePage(): void
    {
        $this->enterSite('/site', 1);
        $this->assertNull($this->lookupResponse(
            ['/site/child/page.html'],
            '/child/page',
            ['/site/child' => 2, '/site' => 1]
        ));
    }

    public function testParentSiteRequestStillServesItsOwnPage(): void
    {
        $this->enterSite('/site', 1);
        $response = $this->lookupResponse(
            ['/site/page.html'],
            '/page',
            ['/site/child' => 2, '/site' => 1]
        );
        $this->assertNotNull($response);
        $this->assertSame('cached:/site/page.html', $response->getContent());
    }

    public function testMainDomainDoesNotServeCachedPageStoredUnderSiteHostPrefix(): void
    {
        // with use_main_domain, pages of a site are stored as /<site main domain>/<path>.html
        $site = Site::create(['rootId' => 1, 'domains' => [], 'mainDomain' => 'site-a.example']);
        $site->save();

        try {
            $this->assertNull($this->lookupResponse(
                ['/site-a.example/products.html'],
                '/site-a.example/products',
                ['/site1' => 1],
                true
            ));
        } finally {
            $site->delete();
        }
    }

    public function testMainDomainDoesNotServeCachedPageStoredUnderSystemDomainPrefixOfSiteWithoutMainDomain(): void
    {
        // with use_main_domain, a site without a main domain is stored below the system domain folder
        RuntimeCache::set('pimcore_system_settings_config', ['general' => ['domain' => 'main.example']]);
        $site = Site::create(['rootId' => 1, 'domains' => ['site-b.example'], 'mainDomain' => '']);
        $site->save();

        try {
            $this->assertNull($this->lookupResponse(
                ['/main.example/products.html'],
                '/main.example/products',
                ['/site1' => 1],
                true
            ));
        } finally {
            $site->delete();
            RuntimeCache::getInstance()->offsetUnset('pimcore_system_settings_config');
        }
    }
}
