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

use Exception;
use Pimcore\Logger;
use Pimcore\Model\Asset;
use Pimcore\Model\Element;
use Pimcore\Tool\Admin;
use Sabre\DAV;
use Sabre\DAV\Exception\Forbidden;

/**
 * @internal
 */
class Tree extends DAV\Tree
{
    /**
     * Resolves a node for the node-based WebDAV operations (PROPFIND, LOCK, GET, PUT, DELETE, MKCOL,
     * MOVE, ...). Anonymous requests never reach a node this way, so operations - like PROPFIND and
     * LOCK - that don't call any of the permission-gated Folder/File methods themselves can no longer
     * leak asset metadata or place locks without authentication. This is an authentication check
     * only; per-asset authorization of LOCK is done by LockAuthorizationPlugin before the lock is
     * stored. Inactive users are rejected like anonymous requests.
     *
     * Operations that never resolve a node (UNLOCK only talks to the lock backend) are guarded by
     * AuthenticationPlugin, which rejects anonymous requests before Sabre dispatches any method.
     *
     * @param string $path
     *
     * @throws Forbidden
     */
    public function getNodeForPath($path): DAV\INode
    {
        if (!Service::isActiveUser(Admin::getCurrentUser())) {
            throw new Forbidden('No valid authenticated user available');
        }

        return parent::getNodeForPath($path);
    }

    /**
     * Moves a file/directory. Inactive or otherwise invalid users are rejected.
     *
     * @param string $sourcePath
     * @param string $destinationPath
     */
    public function move($sourcePath, $destinationPath): void
    {
        $user = Admin::getCurrentUser();
        if (!Service::isActiveUser($user)) {
            throw new Forbidden('No valid authenticated user available');
        }

        $nameParts = explode('/', $sourcePath);
        $nameParts[count($nameParts) - 1] = Element\Service::getValidKey($nameParts[count($nameParts) - 1], 'asset');
        $sourcePath = implode('/', $nameParts);

        $nameParts = explode('/', $destinationPath);
        $nameParts[count($nameParts) - 1] = Element\Service::getValidKey($nameParts[count($nameParts) - 1], 'asset');
        $destinationPath = implode('/', $nameParts);

        try {
            if (dirname($sourcePath) === dirname($destinationPath)) {
                $asset = Asset::getByPath('/' . $destinationPath);

                if ($asset) {
                    // If we got here, this means the destination exists, and needs to be overwritten
                    // NB: due to the nature of how the WebDav might be used with third party software (like Photoshop),
                    // a move in here it has to be an overwrite in the history of destination file to keep the file
                    // history and make it seamlessly and quickly reverted within the file change history.
                    // It also helps keeping the hardcoded reference or dependencies of a specific asset ID that might
                    // be used elsewhere in the project that users/collaborators given only WebDav access have
                    // no control nor access.
                    $sourceAsset = Asset::getByPath('/' . $sourcePath);
                    $asset->setData($sourceAsset->getData());

                }

                // see: Asset\WebDAV\File::delete() why this is necessary
                $log = Asset\WebDAV\Service::getDeleteLog();
                if (!$asset && array_key_exists('/' .$destinationPath, $log)) {
                    // Returns null when the entry is not correctly signed or does not rebuild into an
                    // Asset, so the fallback below still resolves the source asset. See
                    // restoreDeletedAsset() for why the payload needs object deserialization.
                    $restored = Asset\WebDAV\Service::restoreDeletedAsset(
                        '/' . $destinationPath,
                        $log['/' . $destinationPath]
                    );
                    if ($restored !== null) {
                        $asset = $restored;
                        $sourceAsset = Asset::getByPath('/' . $sourcePath);
                        $asset->setData($sourceAsset->getData());
                    }
                }

                if (!$asset) {
                    $asset = Asset::getByPath('/' . $sourcePath);
                }

                // Only require the "rename" permission when the filename actually changes. On the
                // overwrite paths above $asset is resolved from the destination, so setFilename()
                // below is a no-op there and the MOVE is not a rename - gating it would break the
                // safe-save flow of third party software described above.
                if ($asset->getFilename() !== basename($destinationPath) && !$asset->isAllowed('rename', $user)) {
                    throw new Forbidden('Missing "rename" permission');
                }

                $asset->setFilename(basename($destinationPath));
            } else {
                $asset = Asset::getByPath('/' . $sourcePath);
                $parent = Asset::getByPath('/' . dirname($destinationPath));

                // Authorize against the source's original parent chain before it is mutated below:
                // a cross-directory move both removes the asset from its source folder (delete) and
                // would let a subsequent WebDAV GET read it back under the destination's permissions
                // (view), so both must be granted on the source side independently of the
                // destination's create/publish checks that follow.
                if (!$asset->isAllowed('view', $user) || !$asset->isAllowed('delete', $user)) {
                    throw new Forbidden('No permission to move asset out of source folder');
                }

                $asset->setPath($parent->getRealFullPath() . '/');
                $asset->setParentId($parent->getId());
            }

            if (isset($parent)) {
                if (!$parent->isAllowed('create', $user)) {
                    throw new Forbidden('No create permission on destination folder');
                }
            }

            if (!$asset->isAllowed('publish', $user)) {
                throw new Forbidden('No publish permission on target asset');
            }

            if (isset($sourceAsset) && !$sourceAsset->isAllowed('delete', $user)) {
                throw new Forbidden('No delete permission on source');
            }

            // A folder has no data that could end up in the destination: overwriting with a folder only removes
            // the source. Nothing is saved afterwards that could fail once the deletion is irreversible, and a
            // refused deletion leaves the destination unmodified.
            if (isset($sourceAsset) && $sourceAsset instanceof Asset\Folder) {
                Service::deleteAsset($sourceAsset, $user);

                return;
            }

            $asset->setUserModification($user->getId());
            $asset->save();

            if (isset($sourceAsset)) {
                Service::deleteAsset($sourceAsset, $user);
            }
        } catch (Forbidden $e) {
            throw $e;
        } catch (Exception $e) {
            Logger::error((string) $e);

            throw $e;
        }
    }
}
