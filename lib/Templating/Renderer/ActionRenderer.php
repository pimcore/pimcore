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

namespace Pimcore\Templating\Renderer;

use Pimcore\Http\Request\Resolver\PimcoreContextResolver;
use Pimcore\Model\Document;
use Pimcore\Templating\TwigDefaultDelegatingEngine;
use Symfony\Bridge\Twig\Extension\HttpKernelRuntime;
use Symfony\Cmf\Bundle\RoutingBundle\Routing\DynamicRouter;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Twig\Sandbox\SecurityError;

/**
 * @internal
 */
class ActionRenderer
{
    protected HttpKernelRuntime $httpKernelRuntime;

    private ?TwigDefaultDelegatingEngine $templatingEngine;

    public function __construct(
        HttpKernelRuntime $httpKernelRuntime,
        ?TwigDefaultDelegatingEngine $templatingEngine = null
    ) {
        $this->httpKernelRuntime = $httpKernelRuntime;
        $this->templatingEngine = $templatingEngine;
    }

    /**
     * Render an URI
     *
     * @param mixed $uri     A URI
     * @param array  $options An array of options
     *
     * @throws SecurityError when called while a sandboxed template is rendered
     *
     * @see HttpKernelRuntime::renderFragment()
     */
    public function render(mixed $uri, array $options = []): string
    {
        // template code of a sandboxed render must not start a sub-request, which would run with the
        // identity of the user who renders the template
        if ($this->templatingEngine?->isSandboxed() === true) {
            throw new SecurityError('Rendering a fragment is not allowed in a sandboxed template.');
        }

        if ($uri instanceof Document\PageSnippet) {
            $uri = $this->createDocumentReference($uri, $options);
        }

        return $this->httpKernelRuntime->renderFragment($uri, $options);
    }

    /**
     * Create a document controller reference
     *
     *
     */
    public function createDocumentReference(Document\PageSnippet $document, array $attributes = [], array $query = []): ControllerReference
    {
        $attributes = $this->addDocumentAttributes($document, $attributes);

        // the controller is document data, not application code - let Symfony's controller resolver
        // accept only registered controllers (set last, so that the passed attributes can't switch it off)
        $attributes['_check_controller_is_allowed'] = true;

        return new ControllerReference($document->getController(), $attributes, $query);
    }

    /**
     * Add document params to params array
     */
    public function addDocumentAttributes(Document\PageSnippet $document, array $attributes = [], string $context = PimcoreContextResolver::CONTEXT_DEFAULT): array
    {
        // document needs to be rendered with default context as the context guesser can't resolve the
        // context from a fragment route
        $attributes[PimcoreContextResolver::ATTRIBUTE_PIMCORE_CONTEXT] = $context;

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
