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

namespace Pimcore\Model\Asset\WebDAV;

use Pimcore\Model\Asset;
use Pimcore\Model\Element;
use Pimcore\Model\User;
use Pimcore\Tool\Admin;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Locks\Plugin as LocksPlugin;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Authorizes LOCK requests (new locks and refreshes) before Sabre's locks plugin stores them.
 *
 * A lock reserves the resource for writing, so it requires the "publish" permission on an existing
 * target, or the "create" permission on the parent folder when the lock creates a new (empty)
 * resource. Collections may only be locked with "Depth: 0". Every denial uses the same message,
 * so hidden and non-existent targets cannot be told apart.
 *
 * @internal
 */
final class LockAuthorizationPlugin extends ServerPlugin
{
    private const DENIED_MESSAGE = 'No permission to lock this resource';

    private ?Server $server = null;

    public function initialize(Server $server): void
    {
        $this->server = $server;
        // after AuthenticationPlugin (10), ahead of the default priority (100) of Sabre's lock plugin
        $server->on('beforeMethod:LOCK', [$this, 'beforeLock'], 20);
    }

    /**
     * @throws Forbidden
     */
    public function beforeLock(RequestInterface $request, ResponseInterface $response): void
    {
        $user = Admin::getCurrentUser();
        if (!Service::isActiveUser($user)) {
            throw new Forbidden(self::DENIED_MESSAGE);
        }

        // the body may be a stream which can only be read once, so put it back for the locks plugin
        $body = $request->getBodyAsString();
        $request->setBody($body);
        $isNewLock = $body !== '';
        if (!$isNewLock) {
            $this->rejectRecursiveLocks($request);
        }

        $segments = $this->normalizePath($request->getPath());
        // the lock is stored under the requested path, so it must be the canonical path that is authorized
        if (implode('/', $segments) !== trim($request->getPath(), '/')) {
            throw new Forbidden(self::DENIED_MESSAGE);
        }
        $asset = $segments === [] ? Asset::getById(1) : Asset::getByPath('/' . implode('/', $segments));

        if ($asset instanceof Asset) {
            $this->authorizeExistingTarget($asset, $user, $isNewLock, $request);

            return;
        }

        array_pop($segments);
        $parent = $segments === [] ? Asset::getById(1) : Asset::getByPath('/' . implode('/', $segments));
        if (!$parent instanceof Asset\Folder || !$parent->isAllowed('create', $user)) {
            throw new Forbidden(self::DENIED_MESSAGE);
        }
    }

    public function getPluginName(): string
    {
        return 'pimcore-lock-authorization';
    }

    /**
     * @throws Forbidden
     */
    private function authorizeExistingTarget(Asset $asset, User $user, bool $isNewLock, RequestInterface $request): void
    {
        if (!$asset->isAllowed('publish', $user)) {
            throw new Forbidden(self::DENIED_MESSAGE);
        }

        if ($isNewLock && $asset instanceof Asset\Folder && !$this->isDepthZero($request)) {
            throw new Forbidden(self::DENIED_MESSAGE);
        }
    }

    /**
     * A refresh keeps the depth of the stored lock, so recursive locks stored before this check existed
     * must not be extended: refuse to refresh any lock with a non-zero depth covering the target.
     *
     * @throws Forbidden
     */
    private function rejectRecursiveLocks(RequestInterface $request): void
    {
        $locksPlugin = $this->server?->getPlugin('locks');
        if (!$locksPlugin instanceof LocksPlugin) {
            return;
        }

        foreach ($locksPlugin->getLocks($request->getPath()) as $lock) {
            if ($lock->depth !== 0) {
                throw new Forbidden(self::DENIED_MESSAGE);
            }
        }
    }

    /**
     * Sabre treats a missing or unknown Depth header as "infinity" for LOCK.
     */
    private function isDepthZero(RequestInterface $request): bool
    {
        $depth = $request->getHeader('Depth');

        return $depth !== null && ctype_digit($depth) && (int) $depth === 0;
    }

    /**
     * Normalizes every path segment the same way Folder::getChild() does while Sabre walks the tree.
     *
     * @return string[]
     */
    private function normalizePath(string $path): array
    {
        $segments = [];
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }
            $segments[] = Element\Service::getValidKey($segment, 'asset');
        }

        return $segments;
    }
}
