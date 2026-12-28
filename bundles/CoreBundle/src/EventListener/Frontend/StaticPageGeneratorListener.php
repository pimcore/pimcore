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

namespace Pimcore\Bundle\CoreBundle\EventListener\Frontend;

use DateTimeInterface;
use Exception;
use Pimcore\Bundle\CoreBundle\EventListener\Traits\PimcoreContextAwareTrait;
use Pimcore\Bundle\CoreBundle\EventListener\Traits\StaticPageContextAwareTrait;
use Pimcore\Cache\FullPage\SessionStatus;
use Pimcore\Config;
use Pimcore\Document\StaticPageGenerator;
use Pimcore\Event\DocumentEvents;
use Pimcore\Event\Model\DocumentEvent;
use Pimcore\Http\Request\Resolver\DocumentResolver;
use Pimcore\Http\Request\Resolver\PimcoreContextResolver;
use Pimcore\Http\RequestHelper;
use Pimcore\Logger;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Site;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tool\Frontend;
use Pimcore\Tool\Storage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
class StaticPageGeneratorListener implements EventSubscriberInterface
{
    use PimcoreContextAwareTrait;
    use StaticPageContextAwareTrait;

    public function __construct(
        protected StaticPageGenerator $staticPageGenerator,
        protected DocumentResolver $documentResolver,
        protected RequestHelper $requestHelper,
        private Config $config,
        private SessionStatus $sessionStatus
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            DocumentEvents::POST_ADD => 'onPostAddUpdateDeleteDocument',
            DocumentEvents::POST_DELETE => 'onPostAddUpdateDeleteDocument',
            DocumentEvents::POST_UPDATE => 'onPostAddUpdateDeleteDocument',
            KernelEvents::REQUEST => ['onKernelRequest', 510], //this must run before targeting listener
            KernelEvents::RESPONSE => ['onKernelResponse', -120], //this must run after code injection listeners
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$this->checkValidRequest($request)) {
            return;
        }

        $config = $this->config['documents'];
        if (!$config['static_page_router']['enabled']) {
            return;
        }

        $routePattern = $config['static_page_router']['route_pattern'];
        if (!empty($routePattern) && !@preg_match($routePattern, $request->getPathInfo())) {
            return;
        }

        try {
            $documentPath = $this->resolveRequestDocumentPath($request);
            if ($documentPath === null || !$this->isCacheLookupAllowed($documentPath)) {
                // let the router decide, it enforces the site isolation of documents
                return;
            }

            $storage = Storage::get('document_static');
            $filename = null;
            foreach ($this->getStorageCandidates($request, $documentPath) as $candidate) {
                if ($storage->fileExists($candidate)) {
                    $filename = $candidate;

                    break;
                }
            }

            if ($filename !== null) {
                $content = $storage->read($filename);
                $date = date(DateTimeInterface::ATOM, $storage->lastModified($filename));

                $reponse = new Response(
                    $content, Response::HTTP_OK, [
                    'Content-Type' => 'text/html',
                    'X-Pimcore-Static-Page-Last-Modified' => $date,
                ]
                );

                $event->setResponse($reponse);
            }
        } catch (Exception $e) {
            Logger::error($e->getMessage());
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$this->checkValidRequest($request)) {
            return;
        }

        //return if request is from StaticPageGenerator
        if ($request->attributes->has('pimcore_static_page_generator')) {
            return;
        }

        // only inject analytics code on non-admin requests
        if (!$this->matchesPimcoreContext($request, PimcoreContextResolver::CONTEXT_DEFAULT)
            && !$this->matchesStaticPageContext($request)) {
            return;
        }

        $response = $event->getResponse();
        if ($response->getStatusCode() !== Response::HTTP_OK
            || $response->headers->hasCacheControlDirective('no-store')) {
            return;
        }

        // a response rendered with session data may be personalized, don't persist it for everyone
        if ($this->sessionStatus->isDisabledBySession($request)) {
            return;
        }

        $document = $this->documentResolver->getDocument();

        if ($document instanceof Page
            && $document->getStaticGeneratorEnabled()
            && $this->matchesRequestPath($request, $document)
        ) {
            $this->staticPageGenerator->generate($document, ['response' => $response->getContent()]);
        }
    }

    /**
     * Ensures the document resolved for this request (which may be a fallback ancestor,
     * see DocumentFallbackListener) is actually the document addressed by the request path,
     * so the generated cache entry is written under a key that matches its own content.
     */
    private function matchesRequestPath(Request $request, Page $document): bool
    {
        $decodedPath = rawurldecode($request->getPathInfo());
        if (!$this->isSafeDecodedPath($decodedPath)) {
            return false;
        }

        // pretty URLs are site-relative and routed against the original request path
        // (see DocumentRouteHandler::matchRequest()), so they must not get the site root prefix
        if ($prettyUrl = $document->getPrettyUrl()) {
            return $prettyUrl === $decodedPath;
        }

        try {
            // the site root document is not necessarily a top-level document, so compare with its full path
            $requestPath = $this->resolveRequestDocumentPath($request);
        } catch (Exception $e) {
            Logger::error($e->getMessage());

            return false;
        }

        return $document->getRealFullPath() === $requestPath;
    }

    /**
     * Only paths owned by the context of the current request may be answered from the static storage:
     * on a site request the key must be inside the current site root, otherwise it must not belong to any site.
     */
    private function isCacheLookupAllowed(string $documentPath): bool
    {
        if (Site::isSiteRequest()) {
            $site = Site::getCurrentSite();
            $rootPath = rtrim($site->getRootPath(), '/');

            // the owning site must be the current one, pages of nested sites belong to their own site
            return str_starts_with(rtrim($documentPath, '/') . '/', $rootPath . '/')
                && Frontend::getSiteIdForPath($documentPath) === Frontend::getSiteIdForPath($rootPath);
        }

        if (str_starts_with($documentPath, '/%site_') || $this->isSiteDomainStoragePath($documentPath)) {
            return false;
        }

        return Frontend::getSiteIdForPath($documentPath) === null;
    }

    /**
     * Storage keys to look up: the document path and, on a site request, the pretty URL key of the current site
     * (see StaticPageGenerator::getStoragePath()), which is not below the site root.
     *
     * @return string[]
     */
    private function getStorageCandidates(Request $request, string $documentPath): array
    {
        $candidates = [$documentPath . '.html'];

        $prettyUrl = rawurldecode($request->getPathInfo());
        if (!Site::isSiteRequest() || $prettyUrl === '/') {
            return $candidates;
        }

        $site = Site::getCurrentSite();
        if ($this->config['documents']['static_page_generator']['use_main_domain'] ?? false) {
            $domain = $site->getMainDomain() ?: (SystemSettingsConfig::get()['general']['domain'] ?? null);
            if (is_string($domain) && $domain !== '') {
                $candidates[] = '/' . $domain . $prettyUrl . '.html';
            }
        } elseif ($site->getId()) {
            $candidates[] = '/%site_' . $site->getId() . $prettyUrl . '.html';
        }

        return $candidates;
    }

    /**
     * With the main domain storage layout, pages are stored below a folder named after the domain of their site,
     * or after the system domain for sites without a main domain.
     */
    private function isSiteDomainStoragePath(string $documentPath): bool
    {
        if (!($this->config['documents']['static_page_generator']['use_main_domain'] ?? false)) {
            return false;
        }

        $firstSegment = explode('/', ltrim($documentPath, '/'))[0];
        if ($firstSegment === '') {
            return false;
        }

        $systemDomain = SystemSettingsConfig::get()['general']['domain'] ?? null;

        return $firstSegment === $systemDomain || Site::getByDomain($firstSegment) instanceof Site;
    }

    /**
     * Rejects decoded paths with relative segments, backslashes or NUL bytes, which never address a document.
     */
    private function isSafeDecodedPath(string $path): bool
    {
        if (str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function resolveRequestDocumentPath(Request $request): ?string
    {
        $path = '';
        $filename = rawurldecode($request->getPathInfo());

        if (!$this->isSafeDecodedPath($filename)) {
            return null;
        }

        if (Site::isSiteRequest()) {
            if ($request->getPathInfo() === '/') {
                // the site root document is not necessarily a top-level document
                return Site::getCurrentSite()->getRootPath();
            }

            $path = Site::getCurrentSite()->getRootPath();
        }

        return $path . $filename;
    }

    public function onPostAddUpdateDeleteDocument(DocumentEvent $e): void
    {
        $document = $e->getDocument();

        if ($e->hasArgument('saveVersionOnly') || $e->hasArgument('autoSave')) {
            return;
        }

        if ($document instanceof PageSnippet) {
            try {
                if ($document->getStaticGeneratorEnabled()
                    || $this->staticPageGenerator->pageExists($document)) {
                    $this->staticPageGenerator->remove($document);
                }
            } catch (Exception $e) {
                Logger::error((string) $e);

                return;
            }
        }
    }

    private function checkValidRequest(Request $request): bool
    {
        if ($this->requestHelper->isFrontendRequestByAdmin($request)
            || $request->isXmlHttpRequest()
            || $request->getMethod() !== 'GET'
            || $request->getQueryString() !== null
            || $request->headers->has('Authorization')
            || !in_array('text/html', $request->getAcceptableContentTypes())) {
            return false;
        }

        return true;
    }
}
