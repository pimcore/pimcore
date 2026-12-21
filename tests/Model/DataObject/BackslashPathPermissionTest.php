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

namespace Pimcore\Tests\Model\DataObject;

use Pimcore\Db;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\Element\PermissionChecker;
use Pimcore\Model\Property;
use Pimcore\Model\User;
use Pimcore\Model\User\Workspace\DataObject as ObjectWorkspace;
use Pimcore\Tests\Support\Test\ModelTestCase;

/**
 * LIKE patterns over data object paths must escape the backslash, which may be part of an object key.
 *
 * @group model.dataobject.permissions
 */
class BackslashPathPermissionTest extends ModelTestCase
{
    /** @var User[] */
    private array $users = [];

    protected function tearDown(): void
    {
        foreach ($this->users as $user) {
            $user->delete();
        }
        $this->users = [];
        parent::tearDown();
    }

    private function makeFolder(string $key, int $parentId = 1): Folder
    {
        $folder = new Folder();
        $folder->setKey($key);
        $folder->setParentId($parentId);
        $folder->save();

        return $folder;
    }

    private function makeUser(array $workspaces): User
    {
        $user = new User();
        $user->setParentId(0);
        $user->setName('bs_user_' . uniqid());
        $user->setActive(true);
        $user->setAdmin(false);
        $user->setPermissions(['objects']);
        $user->setWorkspacesObject($workspaces);
        $user->save();
        $this->users[] = $user;

        return $user;
    }

    private function ws(AbstractObject $o, bool $allow): ObjectWorkspace
    {
        $w = new ObjectWorkspace();
        $w->setCid($o->getId());
        $w->setCpath($o->getRealFullPath());
        foreach (['list', 'view', 'save', 'publish', 'rename', 'create', 'delete', 'settings', 'versions', 'properties'] as $p) {
            $w->{'set' . ucfirst($p)}($allow);
        }

        return $w;
    }

    private function fresh(int $id): AbstractObject
    {
        return AbstractObject::getById($id, ['force' => true]);
    }

    private function renameAndAssert(string $middleKey): void
    {
        $uid = uniqid();
        $parent = $this->makeFolder('team' . $uid);
        $child = $this->makeFolder('secret', $parent->getId());
        $prop = new Property();
        $prop->setName('p');
        $prop->setType('text');
        $prop->setData('x');
        $child->setProperties(['p' => $prop]);
        $child->save();

        $user = $this->makeUser([$this->ws($parent, true), $this->ws($child, false)]);

        foreach ([$middleKey . $uid, 'team_renamed_for_2027_' . $uid] as $newKey) {
            $parent = $this->fresh($parent->getId());
            $parent->setKey($newKey);
            $parent->save();

            $prefix = '/' . $newKey . '/';
            $db = Db::get();
            $this->assertSame($prefix . 'secret', $db->fetchOne('SELECT CONCAT(path, `key`) FROM objects WHERE id = ?', [$child->getId()]));
            $this->assertSame($prefix . 'secret', $db->fetchOne('SELECT cpath FROM users_workspaces_object WHERE cid = ? AND userId = ?', [$child->getId(), $user->getId()]));
            $this->assertSame($prefix . 'secret', $db->fetchOne("SELECT cpath FROM properties WHERE cid = ? AND ctype = 'object'", [$child->getId()]));

            $c = $this->fresh($child->getId());
            foreach (['view', 'save', 'publish', 'rename', 'create'] as $type) {
                $this->assertFalse($c->isAllowed($type, $user), $type . ' must stay denied after rename to ' . $newKey);
            }
        }
    }

    public function testRenameThroughBackslashKeepsDescendantDenied(): void
    {
        $this->renameAndAssert('team\\x');
    }

    public function testRenameWithoutBackslashKeepsDescendantDenied(): void
    {
        $this->renameAndAssert('teamx');
    }

    public function testListPermissionDoesNotLeakToBackslashSibling(): void
    {
        $uid = uniqid();
        $plain = $this->makeFolder('lkx' . $uid);
        $child = $this->makeFolder('c', $plain->getId());
        $bs = $this->makeFolder('lk\\x' . $uid);

        $user = $this->makeUser([$this->ws($child, true)]);

        $this->assertTrue($this->fresh($plain->getId())->isAllowed('list', $user));
        $this->assertFalse($this->fresh($bs->getId())->isAllowed('list', $user));
        $this->assertFalse(PermissionChecker::check($this->fresh($bs->getId()), [$user])['list'] ?? false);
    }

    public function testLockedDescendantsOfBackslashFolder(): void
    {
        $uid = uniqid();
        $bs = $this->makeFolder('lo\\x' . $uid);
        $plain = $this->makeFolder('lox' . $uid);
        $plainChild = $this->makeFolder('c', $plain->getId());
        $plainChild->setLocked('self');
        $plainChild->save();

        $this->assertFalse($this->fresh($bs->getId())->isLocked());
        $this->assertFalse($this->fresh($bs->getId())->getDao()->isLocked());

        $bsChild = $this->makeFolder('c', $bs->getId());
        $bsChild->setLocked('self');
        $bsChild->save();
        $this->assertTrue($this->fresh($bs->getId())->getDao()->isLocked());
    }
}
