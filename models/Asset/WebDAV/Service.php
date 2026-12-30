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

use PDO;
use Pimcore;
use Pimcore\Db;
use Pimcore\Db\Helper;
use Pimcore\Event\AssetEvents;
use Pimcore\Event\Model\AssetEvent;
use Pimcore\Model\Asset;
use Pimcore\Model\User;
use Sabre\DAV\Browser\Plugin as BrowserPlugin;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Locks\Backend\PDO as LocksPDO;
use Sabre\DAV\Locks\Plugin as LocksPlugin;
use Sabre\DAV\Server;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 *
 * The WebDAV delete log lets Tree::move() restore a destination that a client deleted and then
 * re-created via a separate MOVE request (e.g. Photoshop). See Asset\WebDAV\File::delete() and
 * Asset\WebDAV\Tree::move().
 *
 * KNOWN LIMITATION (multi-node): the log is stored on the local filesystem
 * (PIMCORE_SYSTEM_TEMP_DIRECTORY), and the DELETE and the follow-up MOVE are separate HTTP
 * requests. In a horizontally-scaled deployment (typical with blob/cloud asset storage) those two
 * requests may land on different nodes, so the MOVE won't find the entry and the restore silently
 * degrades to a plain rename (source keeps its own id; the deleted asset's id/metadata are not
 * preserved).
 *
 * TODO (cluster-safe delete log): move this state into a shared backend so it works regardless of
 * which node handles each request. The natural choice is a small DB table (mirroring how the Sabre
 * lock plugin already uses the `webdav_locks` table) or the Pimcore cache/Redis. That would also
 * make the read-modify-write genuinely atomic cluster-wide. Start in File::delete() (writer),
 * Tree::move() (reader), and this class.
 */
class Service
{
    /**
     * Builds the Sabre server behind the WebDAV endpoint, rooted at the asset home folder.
     *
     * @throws NotFound if the asset home folder does not exist
     */
    public static function createServer(string $baseUri, bool $browserPluginEnabled = false): Server
    {
        $homeDir = Asset::getById(1);
        if (!$homeDir instanceof Asset) {
            // without this the Folder constructor fails with a TypeError, which the controller
            // turns into an empty 200 response
            throw new NotFound('WebDAV root not found');
        }

        $server = new Server(new Tree(new Folder($homeDir)));
        $server->setBaseUri($baseUri);

        // guards every method, including those that never resolve a node through the tree (UNLOCK)
        $server->addPlugin(new AuthenticationPlugin());

        // authorizes LOCK (new locks and refreshes) per asset before the locks plugin stores anything
        $server->addPlugin(new LockAuthorizationPlugin());

        /** @var PDO $pdo */
        $pdo = Db::get()->getNativeConnection();
        $lockBackend = new LocksPDO($pdo);
        $lockBackend->tableName = 'webdav_locks';
        $server->addPlugin(new LocksPlugin($lockBackend));

        // the HTML directory listing and its POST-based creation form are opt-in, so the endpoint
        // serves WebDAV clients only unless explicitly enabled
        if ($browserPluginEnabled) {
            $server->addPlugin(new BrowserPlugin());
        }

        return $server;
    }

    /**
     * The one rule the WebDAV authentication boundaries (AuthenticationPlugin, Tree and
     * LockAuthorizationPlugin) apply: a request needs an authenticated user whose active flag is
     * true and whose account has two-factor authentication neither enabled nor required. The
     * endpoint authenticates with HTTP Basic, which cannot carry a second factor, so such accounts
     * are refused like anonymous requests; they need a separate account without two-factor.
     *
     * @phpstan-assert-if-true User $user
     *
     * @psalm-assert-if-true User $user
     */
    public static function isActiveUser(?User $user): bool
    {
        return $user instanceof User
            && $user->isActive()
            && !$user->getTwoFactorAuthentication('required')
            && !$user->getTwoFactorAuthentication('enabled');
    }

    public static function getDeleteLogFile(): string
    {
        return PIMCORE_SYSTEM_TEMP_DIRECTORY . '/webdav-delete.dat';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function getDeleteLog(): array
    {
        $log = [];
        if (file_exists(self::getDeleteLogFile())) {
            $raw = file_get_contents(self::getDeleteLogFile());
            if (is_string($raw)) {
                // the log file itself only holds scalar entries (path => [id, timestamp,
                // properties, metadata, customSettings]), so THIS unserialize never needs to
                // instantiate objects. Date-type property rows do hold a serialized datetime,
                // but Tree::restoreProperties() re-hydrates those with an explicit
                // DateTime/Carbon allowlist - nothing read from the log is fed to a
                // permissive unserializer.
                $log = unserialize($raw, ['allowed_classes' => false]);
            }

            if (!is_array($log)) {
                $log = [];
            } else {
                // cleanup old entries
                $tmpLog = [];
                foreach ($log as $path => $data) {
                    if ($data['timestamp'] > (time() - 30)) { // remove 30 seconds old entries
                        $tmpLog[$path] = $data;
                    }
                }

                $log = $tmpLog;
            }
        }

        return $log;
    }

    /**
     * Removes one entry from the delete log. Tree::move() consumes an entry with the restore it
     * drives: an entry is good for exactly one restore. Left in the log, it would keep naming an id
     * that is live again, and a later MOVE onto the same path within the log's lifetime would reuse
     * that id against whatever asset holds it by then.
     */
    public static function consumeDeleteLogEntry(string $path): void
    {
        $log = self::getDeleteLog();
        unset($log[$path]);
        self::saveDeleteLog($log);
    }

    public static function saveDeleteLog(array $log): void
    {
        // cleanup old entries
        $tmpLog = [];
        foreach ($log as $path => $data) {
            if ($data['timestamp'] > (time() - 30)) { // remove 30 seconds old entries
                $tmpLog[$path] = $data;
            }
        }

        $filesystem = new Filesystem();
        $filesystem->dumpFile(self::getDeleteLogFile(), serialize($tmpLog));
    }

    /**
     * Deletes the asset together with its descendants, requiring the "delete" permission on every asset that
     * is removed - the way the Studio API deletes elements.
     *
     * Asset::delete() removes a whole subtree recursively and never looks at the workspace permissions of the
     * descendants, so a deeper, more specific denial would be bypassed by deleting an ancestor folder. The
     * descendants are therefore deleted one by one, deepest first, each after its own permission check; the
     * asset itself comes last. When an asset cannot be deleted, that asset and all of its ancestors are kept,
     * while the assets that were processed before it (deeper in the tree) are already gone.
     *
     * Asset::delete() is only ever called for an asset without children, so its recursion has nothing to
     * remove. Should it find a child nevertheless (one that appeared in the meantime), the deletion is
     * refused and rolled back instead of removing an asset that was never checked.
     *
     * @throws Forbidden
     * @throws Conflict
     */
    public static function deleteAsset(Asset $asset, ?User $user = null): void
    {
        // Asset::delete() refuses the root as well, but only after its descendants would have been deleted here
        if ($asset->getId() === 1) {
            throw new Forbidden('The root asset cannot be deleted');
        }

        // nothing is deleted at all when the asset itself cannot be deleted
        if (!$asset->isAllowed('delete', $user)) {
            throw new Forbidden('Missing "delete" permission');
        }

        // The asset that is deleted right now. Asset::delete() reloads the children of a folder itself, so a
        // child that appeared after the checks below would be removed recursively, without a permission check:
        // the guard refuses the deletion of any other asset below the root while one asset is being deleted.
        $expectedId = null;
        $rootPath = $asset->getRealFullPath() . '/';
        $guard = static function (AssetEvent $event) use (&$expectedId, $rootPath): void {
            $deleted = $event->getAsset();
            if ($deleted->getId() !== $expectedId && str_starts_with($deleted->getRealFullPath(), $rootPath)) {
                throw new Conflict(sprintf('Asset %d appeared while its parent was deleted and was not checked', $deleted->getId()));
            }
        };

        $dispatcher = Pimcore::getEventDispatcher();
        // runs before any other PRE_DELETE listener, so that those never see such a deletion
        $dispatcher->addListener(AssetEvents::PRE_DELETE, $guard, PHP_INT_MAX);

        try {
            if ($asset->hasChildren()) {
                $descendants = new Asset\Listing();
                $descendants->setCondition('`path` LIKE ?', [Helper::escapeLike($asset->getRealFullPath()) . '/%']);
                $descendants->setOrderKey('LENGTH(`path`)', false);
                $descendants->setOrder('DESC');

                foreach ($descendants->loadIdList() as $descendantId) {
                    $descendant = Asset::getById($descendantId);
                    if ($descendant instanceof Asset) {
                        $expectedId = $descendant->getId();
                        self::deleteChildlessAsset($descendant, $user);
                    }
                }
            }

            $expectedId = $asset->getId();
            self::deleteChildlessAsset($asset, $user);
        } finally {
            $dispatcher->removeListener(AssetEvents::PRE_DELETE, $guard);
        }
    }

    /**
     * @throws Forbidden
     * @throws Conflict
     */
    private static function deleteChildlessAsset(Asset $asset, ?User $user): void
    {
        if (!$asset->isAllowed('delete', $user)) {
            throw new Forbidden('Missing "delete" permission');
        }

        // a folder that gained a child since it was listed is not deleted
        if ($asset->hasChildren()) {
            throw new Conflict(sprintf('Asset %d changed while it was deleted: it has children that were not checked', $asset->getId()));
        }

        $asset->delete();
    }
}
