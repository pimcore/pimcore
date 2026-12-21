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
use Pimcore\Model\Asset\WebDAV\Service;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Tests\Support\Test\ModelTestCase;
use ReflectionProperty;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * WebDAV uses HTTP Basic and cannot carry a second factor, so accounts with two-factor
 * authentication enabled or required are not accepted.
 *
 * @group model.asset.webdav
 */
class TwoFactorUserAccessTest extends ModelTestCase
{
    private const BASE_URI = '/asset/webdav/';

    private ?User $createdUser = null;

    private ?TokenInterface $originalToken = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalToken = $this->tokenStorage()->getToken();
    }

    protected function tearDown(): void
    {
        $this->tokenStorage()->setToken($this->originalToken);
        $this->createdUser?->delete();
        $this->createdUser = null;

        parent::tearDown();
    }

    public function testRuleRefusesEnabledTwoFactor(): void
    {
        $user = new User();
        $user->setActive(true);
        $user->setTwoFactorAuthentication('enabled', true);

        $this->assertFalse(Service::isActiveUser($user));
    }

    public function testRuleRefusesRequiredTwoFactor(): void
    {
        $user = new User();
        $user->setActive(true);
        $user->setTwoFactorAuthentication('required', true);

        $this->assertFalse(Service::isActiveUser($user));
    }

    public function testRuleAcceptsActiveUserWithoutTwoFactor(): void
    {
        $user = new User();
        $user->setActive(true);

        $this->assertTrue(Service::isActiveUser($user));
        $this->assertFalse(Service::isActiveUser(null));

        $inactive = new User();
        $inactive->setActive(false);
        $this->assertFalse(Service::isActiveUser($inactive));
    }

    public function testPropfindRefusesEnabledTwoFactorUser(): void
    {
        $this->loginAs($this->createUser(['enabled' => true]));

        $response = $this->propfind();

        $this->assertSame(401, $response->getStatus());
        $this->assertStringStartsWith('Basic ', (string) $response->getHeader('WWW-Authenticate'));
    }

    public function testPropfindRefusesRequiredTwoFactorUser(): void
    {
        $this->loginAs($this->createUser(['required' => true]));

        $response = $this->propfind();

        $this->assertSame(401, $response->getStatus());
        $this->assertStringStartsWith('Basic ', (string) $response->getHeader('WWW-Authenticate'));
    }

    public function testPropfindAcceptsUserWithoutTwoFactor(): void
    {
        $this->loginAs($this->createUser([]));

        $this->assertSame(207, $this->propfind()->getStatus());
    }

    private function propfind(): Response
    {
        $server = Service::createServer(self::BASE_URI);
        $request = new Request('PROPFIND', self::BASE_URI, ['Depth' => '0']);
        $request->setBaseUrl($server->getBaseUri());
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

    private function createUser(array $twoFactor): User
    {
        $user = new User();
        $user->setParentId(0);
        $user->setName('webdav_two_factor_user_' . uniqid());
        $user->setActive(true);
        $user->setPassword('hashed-password-placeholder');
        $user->setAdmin(true);
        foreach ($twoFactor as $key => $value) {
            $user->setTwoFactorAuthentication($key, $value);
        }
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
