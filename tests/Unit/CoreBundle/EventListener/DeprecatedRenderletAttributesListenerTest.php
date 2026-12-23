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

use Pimcore\Bundle\CoreBundle\EventListener\DeprecatedRenderletAttributesListener;
use Pimcore\Tests\Support\Test\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The rule for the parameters of a renderlet controller: everything Pimcore provides is a request attribute,
 * everything that is configured on the renderlet is a query parameter. Reading a custom key from "attributes"
 * is deprecated, "id", "type", "subtype" and the editable config are no custom keys.
 */
class DeprecatedRenderletAttributesListenerTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $deprecations = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->deprecations = [];
        set_error_handler(function (int $errno, string $message): bool {
            $this->deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);
    }

    protected function tearDown(): void
    {
        restore_error_handler();

        parent::tearDown();
    }

    private function createRenderletRequest(): Request
    {
        // what Renderlet::frontend() passes: Pimcore's values and all custom keys as attributes (BC),
        // the element's id/type/subtype (BC) and the custom keys as query
        $request = Request::create('/_fragment', 'GET', ['id' => '12', 'type' => 'asset', 'subtype' => 'folder', 'myParam' => 'foo']);
        $request->attributes->add([
            'id' => 12,
            'type' => 'asset',
            'subtype' => 'folder',
            'template' => null,
            'height' => 400,
            'title' => 'Gallery',
            'myParam' => 'foo',
            'pimcore_request_source' => 'renderlet',
        ]);

        $this->dispatch($request);

        return $request;
    }

    private function dispatch(Request $request): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        (new DeprecatedRenderletAttributesListener())->onKernelRequest(
            new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST)
        );
    }

    public function testRequestsOfOtherSourcesAreNotTouched(): void
    {
        $request = Request::create('/', 'GET', ['myParam' => 'foo']);
        $request->attributes->set('myParam', 'foo');
        $attributes = $request->attributes;
        $query = $request->query;

        $this->dispatch($request);

        $this->assertSame($attributes, $request->attributes);
        $this->assertSame($query, $request->query);
        $request->attributes->get('myParam');
        $this->assertSame([], $this->deprecations);
    }

    public function testElementValuesFromAttributesAreNotDeprecated(): void
    {
        $request = $this->createRenderletRequest();

        $this->assertSame(12, $request->attributes->getInt('id'));
        $this->assertSame('asset', $request->attributes->get('type'));
        $this->assertSame('folder', $request->attributes->get('subtype'));
        $this->assertTrue($request->attributes->has('id'));
        $this->assertSame(['id' => 12], array_intersect_key($request->attributes->all(), ['id' => true]));

        $this->assertSame([], $this->deprecations);
    }

    public function testEditableConfigFromAttributesIsNotDeprecated(): void
    {
        $request = $this->createRenderletRequest();

        $this->assertSame(400, $request->attributes->get('height'));
        $this->assertSame('Gallery', $request->attributes->get('title'));
        $this->assertTrue($request->attributes->has('template'));

        $this->assertSame([], $this->deprecations);
    }

    public function testCustomKeyFromAttributesIsDeprecated(): void
    {
        $request = $this->createRenderletRequest();

        $this->assertSame('foo', $request->attributes->get('myParam'));

        $this->assertCount(1, $this->deprecations);
        $this->assertStringContainsString('"myParam"', $this->deprecations[0]);
        $this->assertStringContainsString('"attributes"', $this->deprecations[0]);
        $this->assertStringContainsString('2027.1', $this->deprecations[0]);
    }

    public function testCustomKeyFromQueryIsNotDeprecated(): void
    {
        $request = $this->createRenderletRequest();

        $this->assertSame('foo', $request->query->get('myParam'));
        $this->assertTrue($request->query->has('myParam'));

        $this->assertSame([], $this->deprecations);
    }

    public function testQueryKeepsItsValues(): void
    {
        $request = $this->createRenderletRequest();

        $this->assertSame(
            ['id' => '12', 'type' => 'asset', 'subtype' => 'folder', 'myParam' => 'foo'],
            $request->query->all()
        );
    }
}
