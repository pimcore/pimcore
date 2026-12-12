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

namespace Pimcore\Document\Editable;

use Exception;
use Pimcore\Document\Editable\Exception\InvalidControllerReferenceException;
use Pimcore\Extension\Document\Areabrick\AreabrickInterface;
use Pimcore\Extension\Document\Areabrick\AreabrickManagerInterface;
use Pimcore\Extension\Document\Areabrick\EditableDialogBoxInterface;
use Pimcore\Extension\Document\Areabrick\Exception\ConfigurationException;
use Pimcore\Extension\Document\Areabrick\PreviewAwareInterface;
use Pimcore\Extension\Document\Areabrick\TemplateAreabrickInterface;
use Pimcore\Http\Request\Resolver\EditmodeResolver;
use Pimcore\Http\RequestHelper;
use Pimcore\Http\ResponseStack;
use Pimcore\HttpKernel\BundleLocator\BundleLocatorInterface;
use Pimcore\HttpKernel\WebPathResolver;
use Pimcore\Model\Document\Editable;
use Pimcore\Model\Document\Editable\Area\Info;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Translation;
use Pimcore\Templating\TwigDefaultDelegatingEngine;
use Pimcore\Tool;
use Pimcore\Translation\Translator;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Bridge\Twig\Extension\HttpKernelRuntime;
use Symfony\Cmf\Bundle\RoutingBundle\Routing\DynamicRouter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Symfony\Component\HttpKernel\Fragment\FragmentRendererInterface;
use Symfony\Component\Templating\EngineInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Extension\SandboxExtension;

/**
 * @internal
 */
class EditableHandler implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected AreabrickManagerInterface $brickManager;

    /**
     * @deprecated since 12.3, will be removed in 13.0. Use Twig\Environment instead.
     */
    protected EngineInterface $templating;

    private ?Environment $twig;

    protected BundleLocatorInterface $bundleLocator;

    protected WebPathResolver $webPathResolver;

    protected RequestHelper $requestHelper;

    protected TranslatorInterface $translator;

    protected ResponseStack $responseStack;

    /**
     * @var array<string, string>
     */
    protected array $brickTemplateCache = [];

    /**
     * @var array<string, array<string, string>> areabrick labels resolved during this request, per locale
     */
    private array $translatedAreabrickLabels = [];

    protected EditmodeResolver $editmodeResolver;

    protected HttpKernelRuntime $httpKernelRuntime;

    protected FragmentRendererInterface $fragmentRenderer;

    protected RequestStack $requestStack;

    public const ATTRIBUTE_AREABRICK_INFO = '_pimcore_areabrick_info';

    /**
     * Areabrick names and descriptions are labels of the editing UI, so they are resolved via the
     * translation domain of the Studio UI when that domain is registered, instead of the website's
     * default domain.
     */
    private const AREABRICK_LABEL_TRANSLATION_DOMAIN = 'studio';

    public function __construct(
        AreabrickManagerInterface $brickManager,
        EngineInterface $templating,
        BundleLocatorInterface $bundleLocator,
        WebPathResolver $webPathResolver,
        RequestHelper $requestHelper,
        TranslatorInterface $translator,
        ResponseStack $responseStack,
        EditmodeResolver $editmodeResolver,
        HttpKernelRuntime $httpKernelRuntime,
        FragmentRendererInterface $fragmentRenderer,
        RequestStack $requestStack,
        ?Environment $twig = null
    ) {
        $this->twig = $twig;
        $this->brickManager = $brickManager;
        $this->templating = $templating;
        $this->bundleLocator = $bundleLocator;
        $this->webPathResolver = $webPathResolver;
        $this->requestHelper = $requestHelper;
        $this->translator = $translator;
        $this->responseStack = $responseStack;
        $this->editmodeResolver = $editmodeResolver;
        $this->httpKernelRuntime = $httpKernelRuntime;
        $this->fragmentRenderer = $fragmentRenderer;
        $this->requestStack = $requestStack;
    }

    public function getAvailableAreablockAreas(Editable\Areablock $editable, array $options): array
    {
        $areas = [];
        foreach ($this->brickManager->getBricks() as $brick) {
            if (!(empty($options['allowed']) || in_array($brick->getId(), $options['allowed']))) {
                continue;
            }

            $name = $brick->getName();
            $desc = $brick->getDescription();
            $icon = $brick->getIcon();
            $limit = $options['limits'][$brick->getId()] ?? null;

            $hasDialogBoxConfiguration = $brick instanceof EditableDialogBoxInterface;

            // autoresolve icon as <bundleName>/Resources/public/areas/<id>/icon.png or <bundleName>/public/areas/<id>/icon.png
            if (null === $icon) {
                $bundle = null;

                try {
                    $bundle = $this->bundleLocator->getBundle($brick);

                    // check if file exists
                    $publicDir = is_dir($bundle->getPath().'/Resources/public') ? $bundle->getPath().'/Resources/public' : $bundle->getPath().'/public';
                    $iconPath = sprintf('%s/areas/%s/icon.png', $publicDir, $brick->getId());
                    if (file_exists($iconPath)) {
                        // build URL to icon
                        $icon = $this->webPathResolver->getPath($bundle, 'areas/' . $brick->getId(), 'icon.png');
                    }
                } catch (Exception $e) {
                    $icon = '';
                }
            }

            $previewHtml = $brick instanceof PreviewAwareInterface
                ? $brick->getPreviewHtml()
                : null;

            if ($this->editmodeResolver->isEditmode()) {
                $name = $this->translateAreabrickLabel($name);
                $desc = $this->translateAreabrickLabel($desc);
            }

            $areas[$brick->getId()] = [
                'name' => $name,
                'description' => $desc,
                'type' => $brick->getId(),
                'icon' => $icon,
                'previewHtml' => $previewHtml,
                'limit' => $limit,
                'needsReload' => $brick->needsReload(),
                'hasDialogBoxConfiguration' => $hasDialogBoxConfiguration,
            ];
        }

        return $areas;
    }

    private function translateAreabrickLabel(string $label): string
    {
        // the translator trims message ids as well
        $label = trim($label);
        if ($label === '') {
            return $label;
        }

        // translating a label unknown to the Studio domain puts it into the in-memory catalogue as its own
        // translation, so a label is resolved only once per locale to keep repeated occurrences consistent
        $locale = $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : '';

        return $this->translatedAreabrickLabels[$locale][$label] ??= $this->resolveAreabrickLabel($label);
    }

    private function resolveAreabrickLabel(string $label): string
    {
        if (!Translation::isAValidDomain(self::AREABRICK_LABEL_TRANSLATION_DOMAIN)) {
            // without the Studio UI domain, the default domain is the only place to translate with
            return $this->translator->trans($label, [], Translation::DOMAIN_DEFAULT);
        }

        // a label maintained in the Studio domain always wins, also when its translation equals the key
        if ($this->hasTranslation($label, self::AREABRICK_LABEL_TRANSLATION_DOMAIN)) {
            return $this->translator->trans($label, [], self::AREABRICK_LABEL_TRANSLATION_DOMAIN);
        }

        // translating creates the missing key in the Studio domain, where the label is meant to be maintained
        $translated = $this->translator->trans($label, [], self::AREABRICK_LABEL_TRANSLATION_DOMAIN);
        if ($translated !== $label) {
            return $translated;
        }

        // labels that were translated in the default domain before must keep working, but they are
        // only looked up there: translating via the default domain would auto-create the missing keys
        return $this->getExistingDefaultDomainTranslation($label) ?? $label;
    }

    private function hasTranslation(string $label, string $domain): bool
    {
        $locale = $this->getTranslatorLocale();

        return $locale !== null && $this->getCatalogueTranslation($label, $domain, $locale) !== null;
    }

    private function getExistingDefaultDomainTranslation(string $label): ?string
    {
        $locale = $this->getTranslatorLocale();
        if ($locale === null) {
            return null;
        }

        // same lookup order as the translator: the locale itself, then its configured fallback languages
        foreach ([$locale, ...Tool::getFallbackLanguagesFor($locale)] as $lookupLocale) {
            $translation = $this->getCatalogueTranslation($label, Translation::DOMAIN_DEFAULT, $lookupLocale);
            if ($translation === null) {
                continue;
            }

            if ($translation === $label) {
                return $translation;
            }

            // the translator only creates keys that are unknown to the catalogue of the locale it translates
            // in, so translating explicitly in the locale that knows the key is safe and yields the complete
            // translator pipeline (link updates, disabled translations, ...) instead of the raw catalogue text
            return $this->translator->trans($label, [], Translation::DOMAIN_DEFAULT, $lookupLocale);
        }

        return null;
    }

    private function getTranslatorLocale(): ?string
    {
        if ($this->translator instanceof TranslatorBagInterface && $this->translator instanceof LocaleAwareInterface) {
            return $this->translator->getLocale();
        }

        return null;
    }

    /**
     * Reads a translation from the catalogue without translating, so that no missing key gets created.
     */
    private function getCatalogueTranslation(string $label, string $domain, string $locale): ?string
    {
        if (!$this->translator instanceof TranslatorBagInterface) {
            return null;
        }

        if ($this->translator instanceof Translator) {
            // makes sure the database translations of the domain are part of the catalogue
            $this->translator->lazyInitialize($domain, $locale);
        }

        $catalogue = $this->translator->getCatalogue($locale);
        if (!$catalogue->has($label, $domain)) {
            return null;
        }

        $translation = $catalogue->get($label, $domain);

        return $translation !== '' ? $translation : null;
    }

    public function renderAreaFrontend(Info $info, array $templateParams = []): string
    {
        $brick = $this->brickManager->getBrick($info->getId());

        $request = $this->requestHelper->getCurrentRequest();
        $brickInfoRestoreValue = $request->attributes->get(self::ATTRIBUTE_AREABRICK_INFO);
        $request->attributes->set(self::ATTRIBUTE_AREABRICK_INFO, $info);

        $info->setRequest($request);

        // call action
        $this->handleBrickActionResult($brick->action($info));

        $params = $info->getParams();
        $params['brick'] = $info;
        $params['info'] = $info;
        $params['instance'] = $brick;

        // check if view template exists and throw error before open tag is rendered
        $viewTemplate = $this->resolveBrickTemplate($brick);
        if (!$this->templating->exists($viewTemplate)) {
            $e = new ConfigurationException(sprintf(
                'The view template "%s" for areabrick "%s" does not exist',
                $viewTemplate,
                $brick->getId()
            ));

            $this->logger->error($e->getMessage());

            throw $e;
        }

        // general parameters
        $editmode = $this->editmodeResolver->isEditmode();

        if (!isset($templateParams['isAreaBlock'])) {
            $templateParams['isAreaBlock'] = false;
        }

        // render complete areabrick
        // passing the engine interface is necessary otherwise rendering a
        // php template inside the twig template returns the content of the php file
        // instead of actually parsing the php template
        $html = $this->templating->render('@PimcoreCore/Areabrick/wrapper.html.twig', array_merge([
            'brick' => $brick,
            'info' => $info,
            'templating' => $this->templating,
            'editmode' => $editmode,
            'viewTemplate' => $viewTemplate,
            'viewParameters' => $params,
        ], $templateParams));

        if ($brickInfoRestoreValue === null) {
            $request->attributes->remove(self::ATTRIBUTE_AREABRICK_INFO);
        } else {
            $request->attributes->set(self::ATTRIBUTE_AREABRICK_INFO, $brickInfoRestoreValue);
        }

        // call post render
        $this->handleBrickActionResult($brick->postRenderAction($info));

        return $html;
    }

    protected function handleBrickActionResult(?Response $result): void
    {
        // if the action result is a response object, push it onto the
        // response stack. this response will be used by the ResponseStackListener
        // and sent back to the client
        if ($result instanceof Response) {
            $this->responseStack->push($result);
        }
    }

    /**
     * Try to get the brick template from getTemplate() method. If method returns null and brick implements
     * TemplateAreabrickInterface, fall back to auto-resolving the template reference. See interface for examples.
     *
     *
     */
    protected function resolveBrickTemplate(AreabrickInterface $brick): ?string
    {
        $cacheKey = sprintf('%s.view', $brick->getId());
        if (isset($this->brickTemplateCache[$cacheKey])) {
            return $this->brickTemplateCache[$cacheKey];
        }

        if ($template = $brick->getTemplate()) {
            return $this->brickTemplateCache[$cacheKey] = $template;
        }

        if ($brick instanceof TemplateAreabrickInterface) {
            return $this->brickTemplateCache[$cacheKey] = $this->buildBrickTemplateReference($brick);
        }

        $e = new ConfigurationException(sprintf(
            'Brick "%s" is configured to have a view template, but does not return a template path and does not implement %s',
            $brick->getId(),
            TemplateAreabrickInterface::class
        ));

        $this->logger->error($e->getMessage());

        throw $e;
    }

    /**
     * Return either bundle or global (= app/Resources) template reference
     *
     *
     */
    protected function buildBrickTemplateReference(TemplateAreabrickInterface $brick): string
    {
        if ($brick->getTemplateLocation() === TemplateAreabrickInterface::TEMPLATE_LOCATION_GLOBAL) {
            return sprintf(
                'areas/%s/view.%s',
                $brick->getId(),
                $brick->getTemplateSuffix()
            );
        }

        $bundleName = $this->bundleLocator->getBundle($brick)->getName();
        if (str_ends_with($bundleName, 'Bundle')) {
            $bundleName = substr($bundleName, 0, -6);
        }

        foreach (['areas', 'Areas'] as $folderName) {
            $templateReference = sprintf(
                '@%s/%s/%s/view.%s',
                $bundleName,
                $folderName,
                $brick->getId(),
                $brick->getTemplateSuffix()
            );

            if ($this->templating->exists($templateReference)) {
                return $templateReference;
            }
        }

        // return the last reference, even we know that it doesn't exist -> let care the templating engine
        return $templateReference;
    }

    /**
     * @throws InvalidControllerReferenceException
     */
    public function renderAction(string $controller, array $attributes = [], array $query = []): string|Response
    {
        $this->assertValidControllerReference($controller);
        $this->assertNotInSandboxedRender($controller);

        $document = $attributes['document'] ?? null;
        if ($document && $document instanceof PageSnippet) {
            unset($attributes['document']);
            $attributes = $this->addDocumentAttributes($document, $attributes);
        }

        // see assertValidControllerReference() - set last, so that the editable config can't switch it off
        $attributes['_check_controller_is_allowed'] = true;

        $uri = new ControllerReference($controller, $attributes, $query);

        if ($this->requestHelper->hasCurrentRequest()) {
            return $this->httpKernelRuntime->renderFragment($uri, $attributes);
        } else {
            // this case could happen when rendering on CLI, e.g. search-reindex ...
            $request = $this->requestHelper->createRequestWithContext();
            $this->requestStack->push($request);
            $response = $this->fragmentRenderer->render($uri, $request, $attributes);
            $this->requestStack->pop();

            return $response;
        }
    }

    /**
     * Every documented/legitimate editable controller reference is a "Class::method" (or
     * "service_id::method") string - see doc/01_Documents/02_Templates/03_Editables/28_Renderlet.md.
     * Symfony's controller resolver also accepts a bare global function name (e.g. "system") as a
     * raw PHP callable when the string contains no "::", which would let an attacker who controls
     * an editable's `controller` config (e.g. via the `pimcore_renderlet` Twig function on
     * attacker-controlled template source) execute arbitrary PHP callables. Reject that form here,
     * before it reaches the fragment renderer / controller resolver.
     *
     * A "Class::method" string can still name any public method, e.g. a static one that runs a shell
     * command. So renderAction() also sets Symfony's "_check_controller_is_allowed" request attribute,
     * which makes the controller resolver accept only registered controllers (services tagged with
     * "controller.service_arguments", subclasses of AbstractController or classes with #[AsController]).
     *
     * @throws InvalidControllerReferenceException
     */
    private function assertValidControllerReference(string $controller): void
    {
        if (!str_contains($controller, '::')) {
            throw new InvalidControllerReferenceException(sprintf(
                'Invalid controller reference "%s": expected the "Class::method" (or "service_id::method") ' .
                'format. A bare function/callable name is not allowed as an editable controller.',
                $controller,
            ));
        }
    }

    /**
     * A controller rendered as a fragment runs with the identity of the user who renders the template.
     * Sandboxed templates hold content written by other users and may only read data, so they must not
     * reach the fragment renderer.
     *
     * @throws InvalidControllerReferenceException
     */
    private function assertNotInSandboxedRender(string $controller): void
    {
        if ($this->isSandboxedRenderInProgress()) {
            throw new InvalidControllerReferenceException(sprintf(
                'Rendering the controller "%s" is not allowed while a sandboxed template is rendered.',
                $controller,
            ));
        }
    }

    private function isSandboxedRenderInProgress(): bool
    {
        if ($this->twig?->hasExtension(SandboxExtension::class) === true
            && $this->twig->getExtension(SandboxExtension::class)->isSandboxed()
        ) {
            return true;
        }

        return $this->templating instanceof TwigDefaultDelegatingEngine && $this->templating->isSandboxed();
    }

    public function addDocumentAttributes(PageSnippet $document, array $attributes = []): array
    {
        // The CMF dynamic router sets the 2 attributes contentDocument and contentTemplate to set
        // a route's document and template. Those attributes are later used by controller listeners to
        // determine what to render. By injecting those attributes into the sub-request we can rely on
        // the same rendering logic as in the routed request.
        $attributes[DynamicRouter::CONTENT_KEY] = $document;

        if ($document->getTemplate()) {
            $attributes[DynamicRouter::CONTENT_TEMPLATE] = $document->getTemplate();
        }

        if ($language = $document->getProperty('language')) {
            $attributes['_locale'] = $language;
        }

        return $attributes;
    }
}
