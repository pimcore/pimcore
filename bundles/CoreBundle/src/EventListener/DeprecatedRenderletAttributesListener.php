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

namespace Pimcore\Bundle\CoreBundle\EventListener;

use Pimcore\Bundle\CoreBundle\Request\DeprecatedRenderletAttributeBag;
use Pimcore\Model\Document\Editable\Renderlet;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Pimcore provides its values to a renderlet controller as request attributes, everything that is configured
 * on the renderlet is passed as query parameter. Reading a custom key from the attributes is deprecated.
 *
 * "id", "type" and "subtype" stay request attributes, so reading them from there does not warn. Reading them
 * from the query cannot warn: Symfony's "InputBag" is final and the type of "Request::$query".
 *
 * @internal
 */
class DeprecatedRenderletAttributesListener implements EventSubscriberInterface
{
    /**
     * The parameters Pimcore provides: request attributes, which are only kept in the query for BC.
     */
    private const ELEMENT_KEYS = ['id', 'type', 'subtype'];

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest'],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ('renderlet' !== $request->attributes->get('pimcore_request_source')) {
            return;
        }

        $customKeys = array_values(array_filter(
            array_map('strval', $request->query->keys()),
            static fn (string $key): bool => !in_array($key, self::ELEMENT_KEYS, true) && !isset(Renderlet::CONFIG_KEYS[$key])
        ));

        $request->attributes = new DeprecatedRenderletAttributeBag(
            parameters: $request->attributes->all(),
            deprecated: $customKeys,
        );
    }
}
