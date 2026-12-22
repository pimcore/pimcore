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
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\DataObject\Unittest;
use Pimcore\Model\Element\PermissionChecker;
use Pimcore\Model\User;
use Pimcore\Tests\Support\Test\ModelTestCase;

/**
 * @group model.dataobject.object
 */
final class BackslashPathLikeTest extends ModelTestCase
{
    /** @var User[] */
    private array $users = [];

    /** @var Folder[] */
    private array $folders = [];

    protected function tearDown(): void
    {
        $db = Db::get();
        foreach ($this->folders as $folder) {
            $db->delete('tree_locks', ['id' => $folder->getId(), 'type' => 'object']);
        }
        foreach ($this->users as $user) {
            $user->delete();
        }
        foreach ($this->folders as $folder) {
            $folder = Folder::getById($folder->getId(), ['force' => true]);
            $folder?->delete();
        }
        $this->users = [];
        $this->folders = [];
        parent::tearDown();
    }

    private function folder(string $key, int $parentId = 1): Folder
    {
        $folder = Folder::create([
            'parentId' => $parentId,
            'key' => $key,
            'userOwner' => 1,
            'userModification' => 1,
            'published' => true,
        ]);
        $this->folders[] = $folder;

        return $folder;
    }

    private function user(array $rules): User
    {
        $user = new User();
        $user->setName('bslash_' . uniqid());
        $user->setPermissions(['objects']);
        $workspaces = [];
        foreach ($rules as [$folder, $allowed]) {
            $ws = new User\Workspace\DataObject();
            $ws->setCid($folder->getId());
            $ws->setCpath($folder->getRealFullPath());
            $ws->setList($allowed);
            $ws->setView($allowed);
            $workspaces[] = $ws;
        }
        $user->setWorkspacesObject($workspaces);
        $user->save();
        $this->users[] = $user;

        return $user;
    }

    private function reload(Folder $folder): Folder
    {
        return Folder::getById($folder->getId(), ['force' => true]);
    }

    public function testRenameKeepsChildPathsAndDenyAfterBackslashRename(): void
    {
        $parent = $this->folder('p' . uniqid());
        $child = $this->folder('c', $parent->getId());
        $user = $this->user([[$parent, true], [$child, false]]);
        $child->setProperty('bslash_prop', 'text', 'v', false, false);
        $child->save();

        $parent->setKey('a\\b' . uniqid());
        $parent->save();
        $parent = $this->reload($parent);
        $parent->setKey($parent->getKey() . '_longer_key');
        $parent->save();

        $parent = $this->reload($parent);
        $child = $this->reload($child);
        $prefix = $parent->getRealFullPath() . '/';
        $this->assertStringStartsWith($prefix, $child->getRealFullPath());

        $db = Db::get();
        $cpath = $db->fetchOne('SELECT cpath FROM users_workspaces_object WHERE cid = ? AND userId = ?', [$child->getId(), $user->getId()]);
        $this->assertStringStartsWith($prefix, (string) $cpath);

        $propCpath = $db->fetchOne(
            'SELECT cpath FROM properties WHERE cid = ? AND ctype = ? AND name = ?',
            [$child->getId(), 'object', 'bslash_prop']
        );
        $this->assertNotFalse($propCpath);
        $this->assertStringStartsWith($prefix, (string) $propCpath);

        $this->assertTrue($parent->isAllowed('view', $user));
        $this->assertFalse($child->isAllowed('view', $user));
    }

    public function testListPermissionDoesNotLeakFromSimilarFolder(): void
    {
        $suffix = uniqid();
        $bs = $this->folder('a\\b' . $suffix);
        $plain = $this->folder('ab' . $suffix);
        $plainChild = $this->folder('leaf', $plain->getId());
        $user = $this->user([[$plainChild, true]]);

        $this->assertFalse($bs->getDao()->isAllowed('list', $user));
        $this->assertFalse(PermissionChecker::check($bs, [$user])['list'] ?? false);

        $bsLeaf = $this->folder('leaf', $bs->getId());
        $user2 = $this->user([[$bsLeaf, true]]);
        $this->assertTrue($bs->getDao()->isAllowed('list', $user2));
    }

    public function testLockQueriesOnBackslashFolder(): void
    {
        $suffix = uniqid();
        $bs = $this->folder('a\\b' . $suffix);
        $plain = $this->folder('ab' . $suffix);
        $bsChild = $this->folder('c', $bs->getId());
        $plainChild = $this->folder('c', $plain->getId());

        $db = Db::get();
        $db->insert('tree_locks', ['id' => $bsChild->getId(), 'type' => 'object', 'locked' => 'self']);
        $db->insert('tree_locks', ['id' => $plainChild->getId(), 'type' => 'object', 'locked' => 'self']);

        $this->assertTrue($bs->getDao()->isLocked());

        $ids = $bs->getDao()->unlockPropagate();
        $this->assertContains($bsChild->getId(), $ids);
        $this->assertNotContains($plainChild->getId(), $ids);

        $this->assertFalse((bool) $db->fetchOne("SELECT id FROM tree_locks WHERE id = ? AND type = 'object'", [$bsChild->getId()]));
        $this->assertNotFalse($db->fetchOne("SELECT id FROM tree_locks WHERE id = ? AND type = 'object'", [$plainChild->getId()]));

        $db->delete('tree_locks', ['id' => $plainChild->getId(), 'type' => 'object']);
    }

    public function testGetChildPermissionsOnBackslashFolder(): void
    {
        $suffix = uniqid();
        $bs = $this->folder('a\\b' . $suffix);
        $plain = $this->folder('ab' . $suffix);
        $bsChild = $this->folder('c', $bs->getId());
        $plainChild = $this->folder('c', $plain->getId());
        $user = $this->user([[$bsChild, true], [$plainChild, true]]);

        $rows = $bs->getDao()->getChildPermissions('list', $user, false);
        $cids = array_map(static fn (array $r): int => (int) $r['cid'], $rows);
        $this->assertContains($bsChild->getId(), $cids);
        $this->assertNotContains($plainChild->getId(), $cids);
    }

    public function testGetClassesOnBackslashFolder(): void
    {
        $suffix = uniqid();
        $bs = $this->folder('a\\b' . $suffix);
        $plain = $this->folder('ab' . $suffix);

        $this->assertSame([], $bs->getDao()->getClasses());

        $object = new Unittest();
        $object->setOmitMandatoryCheck(true);
        $object->setParentId($bs->getId());
        $object->setUserOwner(1);
        $object->setUserModification(1);
        $object->setKey('o' . uniqid());
        $object->setPublished(true);
        $object->save();

        $classIds = array_map(static fn ($class) => $class->getId(), $bs->getDao()->getClasses());
        $this->assertContains(Unittest::classId(), $classIds);
        $this->assertSame([], $plain->getDao()->getClasses());

        $object->delete();
    }
}
