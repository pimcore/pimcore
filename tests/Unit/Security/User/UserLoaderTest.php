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

namespace Pimcore\Tests\Unit\Security\User;

use PHPUnit\Framework\TestCase;
use Pimcore\Http\RequestHelper;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Security\User\UserLoader;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class UserLoaderTest extends TestCase
{
    public function testUserIsKeptUntilReset(): void
    {
        $first = $this->createUser(5, 'first');
        $second = $this->createUser(6, 'second');
        $tokenStorage = new TokenStorage();
        $userLoader = new UserLoader(
            new TokenStorageUserResolver($tokenStorage),
            new RequestHelper(new RequestStack(), new RequestContext())
        );

        $tokenStorage->setToken(new UsernamePasswordToken(new SecurityUser($first), 'test'));
        $this->assertSame($first, $userLoader->getUser());

        $tokenStorage->setToken(new UsernamePasswordToken(new SecurityUser($second), 'test'));
        $this->assertSame($first, $userLoader->getUser());

        $userLoader->reset();
        $this->assertSame($second, $userLoader->getUser());
    }

    private function createUser(int $id, string $name): User
    {
        $user = new User();
        $user->setId($id);
        $user->setName($name);

        return $user;
    }
}
