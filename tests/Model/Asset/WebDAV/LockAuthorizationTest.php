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

namespace Pimcore\Tests\Model\Asset\WebDAV;

use Pimcore;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\WebDAV\Service;
use Pimcore\Model\User;
use Pimcore\Model\User\Workspace\Asset as AssetWorkspace;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;
use ReflectionProperty;
use Sabre\DAV\Locks\Backend\BackendInterface;
use Sabre\DAV\Locks\LockInfo;
use Sabre\DAV\Locks\Plugin as LocksPlugin;
use Sabre\DAV\Server;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * @group model.asset.webdav
 */
class LockAuthorizationTest extends ModelTestCase
{
    private const BASE_URI = '/asset/webdav/';

    private const LOCK_BODY = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope>'
        . '<D:locktype><D:write/></D:locktype><D:owner><D:href>mailto:a@example.com</D:href></D:owner></D:lockinfo>';

    private ?User $createdUser = null;

    private ?TokenInterface $originalToken = null;

    private ?Asset $asset = null;

    private ?Asset\Folder $workspaceFolder = null;

    private ?User\Role $createdRole = null;

    /** @var string[] */
    private array $lockedPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalToken = $this->tokenStorage()->getToken();
    }

    protected function tearDown(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $backend = $this->lockBackend($server);
        foreach ($this->lockedPaths as $path) {
            foreach ($backend->getLocks($path, false) as $lock) {
                $backend->unlock($path, $lock);
            }
        }
        $this->tokenStorage()->setToken($this->originalToken);
        $this->asset?->delete();
        $this->workspaceFolder?->delete();
        $this->createdRole?->delete();
        $this->createdUser?->delete();

        parent::tearDown();
    }

    public function testLockRootRequiresWritePermission(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $this->lockedPaths[] = '';
        $this->loginAs($this->createUser(false));

        $response = $this->dispatch($server, 'LOCK', '', ['Depth' => 'infinity', 'Timeout' => 'Second-600']);

        $this->assertSame(403, $response->getStatus());
        $this->assertCount(0, $this->lockBackend($server)->getLocks('', false));
    }

    public function testLockRequiresPublishPermissionOnFile(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $name = $this->createFile();
        $this->lockedPaths[] = $name;
        $this->loginAs($this->createUser(false));

        $response = $this->dispatch($server, 'LOCK', $name, ['Depth' => '0', 'Timeout' => 'Second-600']);

        $this->assertSame(403, $response->getStatus());
        $this->assertCount(0, $this->lockBackend($server)->getLocks($name, false));
    }

    public function testRecursiveCollectionLockIsRejected(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $this->lockedPaths[] = '';
        $this->loginAs($this->createUser(true));

        $response = $this->dispatch($server, 'LOCK', '', ['Depth' => 'infinity', 'Timeout' => 'Second-600']);

        $this->assertSame(403, $response->getStatus());
        $this->assertCount(0, $this->lockBackend($server)->getLocks('', false));
    }

    public function testLockOfPermittedFileStillWorks(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $name = $this->createFile();
        $this->lockedPaths[] = $name;
        $this->loginAs($this->createUser(true));

        $response = $this->dispatch($server, 'LOCK', $name, ['Depth' => '0', 'Timeout' => 'Second-600']);

        $this->assertSame(200, $response->getStatus());
        $this->assertCount(1, $this->lockBackend($server)->getLocks($name, false));
    }

    public function testRefreshOfRecursiveCollectionLockIsRejected(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $this->lockedPaths[] = '';
        $token = $this->storeRecursiveLock($server, '');
        $this->loginAs($this->createUser(true));

        $response = $this->dispatch(
            $server,
            'LOCK',
            '',
            ['If' => '(<' . $token . '>)', 'Timeout' => 'Second-600'],
            ''
        );

        $this->assertSame(403, $response->getStatus());
    }

    public function testRefreshThroughRecursiveParentLockIsRejected(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $folder = new Asset\Folder();
        $folder->setParent(Asset::getByPath('/'));
        $folder->setKey('lock-authz-dir-' . uniqid());
        $folder->save();
        $this->asset = $folder;
        $file = new Asset();
        $file->setParent($folder);
        $file->setFilename('child.txt');
        $file->setData('some content');
        $file->save();
        $folderPath = $folder->getKey();
        $this->lockedPaths[] = $folderPath;
        $token = $this->storeRecursiveLock($server, $folderPath);
        $this->loginAs($this->createUser(true));

        $response = $this->dispatch(
            $server,
            'LOCK',
            $folderPath . '/child.txt',
            ['If' => '(<' . $token . '>)', 'Timeout' => 'Second-600'],
            ''
        );

        $this->assertSame(403, $response->getStatus());
    }

    public function testRefreshWithoutPublishPermissionIsRejectedAndLockRemains(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $name = $this->createFile();
        $this->lockedPaths[] = $name;
        $token = $this->storeLock($server, $name, 0);
        $this->loginAs($this->createUser(false));

        $response = $this->dispatch(
            $server,
            'LOCK',
            $name,
            ['If' => '(<' . $token . '>)', 'Timeout' => 'Second-600'],
            ''
        );

        $this->assertSame(403, $response->getStatus());
        $locks = $this->lockBackend($server)->getLocks($name, false);
        $this->assertCount(1, $locks);
        $this->assertSame('opaquelocktoken:' . $locks[0]->token, $token);
    }

    public function testRefreshWithPublishPermissionStillWorks(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $name = $this->createFile();
        $this->lockedPaths[] = $name;
        $token = $this->storeLock($server, $name, 0);
        $this->loginAs($this->createUser(true));

        $response = $this->dispatch(
            $server,
            'LOCK',
            $name,
            ['If' => '(<' . $token . '>)', 'Timeout' => 'Second-600'],
            ''
        );

        $this->assertSame(200, $response->getStatus());
        $this->assertCount(1, $this->lockBackend($server)->getLocks($name, false));
    }

    public function testLockOfMissingPathIsAllowedWithCreatePermissionOnParent(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $this->workspaceFolder = TestHelper::createAssetFolder('lock-authz-ws-');
        $path = $this->workspaceFolder->getKey() . '/new-resource.txt';
        $this->lockedPaths[] = $path;
        $this->loginAs($this->createUserWithWorkspace($this->workspaceFolder, true));

        $response = $this->dispatch($server, 'LOCK', $path, ['Depth' => '0', 'Timeout' => 'Second-600']);

        $this->assertContains($response->getStatus(), [200, 201]);
        $this->assertCount(1, $this->lockBackend($server)->getLocks($path, false));
        $this->assertInstanceOf(Asset::class, Asset::getByPath($this->workspaceFolder->getRealFullPath() . '/new-resource.txt'));
    }

    public function testLockOfMissingPathIsForbiddenWithoutCreatePermissionOnParent(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $this->workspaceFolder = TestHelper::createAssetFolder('lock-authz-ws-');
        $path = $this->workspaceFolder->getKey() . '/new-resource.txt';
        $this->lockedPaths[] = $path;
        $this->loginAs($this->createUserWithWorkspace($this->workspaceFolder, false));

        $response = $this->dispatch($server, 'LOCK', $path, ['Depth' => '0', 'Timeout' => 'Second-600']);

        $this->assertSame(403, $response->getStatus());
        $this->assertCount(0, $this->lockBackend($server)->getLocks($path, false));
        $this->assertNull(Asset::getByPath($this->workspaceFolder->getRealFullPath() . '/new-resource.txt'));
    }

    public function testLockPathWithReservedCharactersIsNotStoredUnderNonCanonicalUri(): void
    {
        $server = Service::createServer(self::BASE_URI);
        $asset = new Asset();
        $asset->setParent(Asset::getByPath('/'));
        $asset->setFilename('lock-authz-' . uniqid() . '-reserved.txt');
        $asset->setData('some content');
        $asset->save();
        $this->asset = $asset;

        $rawName = str_replace('-reserved', '#reserved', $asset->getFilename());
        $this->lockedPaths[] = $rawName;
        $this->lockedPaths[] = $asset->getFilename();
        $this->loginAs($this->createUser(true));

        $requestUri = str_replace('#', '%23', $rawName);
        $this->lockedPaths[] = $requestUri;

        $response = $this->dispatch($server, 'LOCK', $requestUri, ['Depth' => '0', 'Timeout' => 'Second-600']);

        $this->assertSame(403, $response->getStatus());
        // a lock must never be recorded under a URI other than the one that was authorized
        $this->assertCount(0, $this->lockBackend($server)->getLocks($requestUri, false));
        $this->assertCount(0, $this->lockBackend($server)->getLocks($rawName, false));
    }

    private function createUserWithWorkspace(Asset $folder, bool $create): User
    {
        $workspace = new AssetWorkspace();
        $workspace->setCid($folder->getId());
        $workspace->setCpath($folder->getRealFullPath());
        $workspace->setList(true);
        $workspace->setView(true);
        $workspace->setCreate($create);

        $role = new User\Role();
        $role->setParentId(0);
        $role->setName('webdav_lock_role_' . uniqid());
        $role->setPermissions(['assets']);
        $role->setWorkspacesAsset([$workspace]);
        $role->save();
        $this->createdRole = $role;

        $user = new User();
        $user->setParentId(0);
        $user->setName('webdav_lock_ws_user_' . uniqid());
        $user->setActive(true);
        $user->setAdmin(false);
        $user->setPermissions(['assets']);
        $user->setRoles([$role->getId()]);
        $user->save();
        $this->createdUser = $user;

        return $user;
    }

    private function storeLock(Server $server, string $uri, int $depth): string
    {
        $lock = new LockInfo();
        $lock->owner = 'seeded';
        $lock->token = uniqid('seeded-', true);
        $lock->timeout = 600;
        $lock->created = time();
        $lock->scope = LockInfo::EXCLUSIVE;
        $lock->depth = $depth;
        $lock->uri = $uri;
        $this->lockBackend($server)->lock($uri, $lock);

        return 'opaquelocktoken:' . $lock->token;
    }

    private function storeRecursiveLock(Server $server, string $uri): string
    {
        $lock = new LockInfo();
        $lock->owner = 'legacy';
        $lock->token = uniqid('legacy-', true);
        $lock->timeout = 600;
        $lock->created = time();
        $lock->scope = LockInfo::EXCLUSIVE;
        $lock->depth = Server::DEPTH_INFINITY;
        $lock->uri = $uri;
        $this->lockBackend($server)->lock($uri, $lock);

        return 'opaquelocktoken:' . $lock->token;
    }

    private function createFile(): string
    {
        $asset = new Asset();
        $asset->setParent(Asset::getByPath('/'));
        $asset->setFilename('lock-authz-' . uniqid() . '.txt');
        $asset->setData('some content');
        $asset->save();
        $this->asset = $asset;

        return $asset->getFilename();
    }

    private function dispatch(Server $server, string $method, string $path, array $headers = [], string $body = self::LOCK_BODY): Response
    {
        $request = new Request($method, self::BASE_URI . $path, $headers);
        $request->setBaseUrl($server->getBaseUri());
        $request->setBody($body);
        $response = new Response();

        $server->httpRequest = $request;
        $server->httpResponse = $response;

        try {
            $server->invokeMethod($request, $response, false);
        } catch (\Sabre\DAV\Exception $e) {
            $response->setStatus($e->getHTTPCode());
        }

        return $response;
    }

    private function lockBackend(Server $server): BackendInterface
    {
        $plugin = $server->getPlugin('locks');
        $this->assertInstanceOf(LocksPlugin::class, $plugin);

        return (new ReflectionProperty(LocksPlugin::class, 'locksBackend'))->getValue($plugin);
    }

    private function createUser(bool $admin): User
    {
        $user = new User();
        $user->setParentId(0);
        $user->setName('webdav_lock_user_' . uniqid());
        $user->setActive(true);
        $user->setPassword('hashed-password-placeholder');
        $user->setAdmin($admin);
        $user->save();
        $this->createdUser = $user;

        return $user;
    }

    private function loginAs(User $user): void
    {
        $this->tokenStorage()->setToken(new UsernamePasswordToken(new SecurityUser($user), 'pimcore_admin'));
    }

    private function tokenStorage(): TokenStorageInterface
    {
        $resolver = Pimcore::getContainer()->get(TokenStorageUserResolver::class);

        return (new ReflectionProperty(TokenStorageUserResolver::class, 'tokenStorage'))->getValue($resolver);
    }
}
