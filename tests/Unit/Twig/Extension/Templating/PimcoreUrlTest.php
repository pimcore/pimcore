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

namespace Pimcore\Tests\Unit\Twig\Extension\Templating;

use Codeception\Test\Unit;
use Pimcore\Http\RequestHelper;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\LinkGeneratorInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Twig\Extension\Templating\PimcoreUrl;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * pimcore_url() merges the query string of the main request into its parameters (unless reset is set).
 * An "object" value from the query string is text or a list, never an object, and must stay a plain parameter.
 *
 * @internal
 */
final class PimcoreUrlTest extends Unit
{
    private function helper(string $query): PimcoreUrl
    {
        $request = Request::create('/news?' . $query);
        $request->attributes->set('_route', 'news');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $routes = new RouteCollection();
        $routes->add('news', new Route('/news'));
        $context = (new RequestContext())->fromRequest($request);

        return new PimcoreUrl(new UrlGenerator($routes, $context), new RequestHelper($requestStack, $context));
    }

    private function linkGenerator(): LinkGeneratorInterface
    {
        return new class() implements LinkGeneratorInterface {
            public function generate(object $object, array $params = []): string
            {
                return '/generated?page=' . $params['parameters']['page'];
            }
        };
    }

    public function testQueryWithoutObjectKeepsParameters(): void
    {
        $this->assertSame('/news?sort=asc&page=2', ($this->helper('sort=asc'))(['page' => 2]));
    }

    public function testWordAsObjectStaysParameter(): void
    {
        $this->assertSame('/news?object=foo&page=2', ($this->helper('object=foo'))(['page' => 2]));
    }

    public function testClassNameWithGetClassAsObjectStaysParameter(): void
    {
        $this->assertSame(
            '/news?object=' . rawurlencode(Concrete::class) . '&page=2',
            ($this->helper('object=' . rawurlencode(Concrete::class)))(['page' => 2])
        );
    }

    public function testClassNameWithGetLinkGeneratorAsObjectStaysParameter(): void
    {
        $this->assertSame(
            '/news?object=' . rawurlencode(ClassDefinition::class) . '&page=2',
            ($this->helper('object=' . rawurlencode(ClassDefinition::class)))(['page' => 2])
        );
    }

    public function testListAsObjectStaysParameter(): void
    {
        $this->assertSame('/news?object%5B0%5D=x&page=2', ($this->helper('object%5B%5D=x'))(['page' => 2]));
    }

    public function testObjectWithLinkGeneratorFromTemplateIsStillUsed(): void
    {
        $object = new class($this->linkGenerator()) {
            public function __construct(private LinkGeneratorInterface $linkGenerator)
            {
            }

            public function getLinkGenerator(): LinkGeneratorInterface
            {
                return $this->linkGenerator;
            }
        };

        $this->assertSame('/generated?page=2', ($this->helper('sort=asc'))(['page' => 2, 'object' => $object]));
    }

    public function testObjectWhoseClassHasLinkGeneratorFromTemplateIsStillUsed(): void
    {
        $class = new class($this->linkGenerator()) {
            public function __construct(private LinkGeneratorInterface $linkGenerator)
            {
            }

            public function getLinkGenerator(): LinkGeneratorInterface
            {
                return $this->linkGenerator;
            }
        };
        $object = new class($class) {
            public function __construct(private object $class)
            {
            }

            public function getClass(): object
            {
                return $this->class;
            }
        };

        $this->assertSame('/generated?page=2', ($this->helper('object=foo'))(['page' => 2, 'object' => $object]));
    }
}
