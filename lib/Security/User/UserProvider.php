<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Security\User;

use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\User as PimcoreUser;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class UserProvider implements UserProviderInterface
{
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $pimcoreUser = PimcoreUser::getByName($identifier);

        if ($pimcoreUser) {
            return $this->buildUser($pimcoreUser);
        }

        throw new UserNotFoundException(sprintf('User %s was not found', $identifier));
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof User) {
            // user is not supported - we only support pimcore users
            throw new UnsupportedUserException();
        }

        // always read the current state from the database, a runtime-cached instance may be stale
        $cacheKey = 'user_' . $user->getId();
        if (RuntimeCache::isRegistered($cacheKey)) {
            RuntimeCache::getInstance()->offsetUnset($cacheKey);
        }

        $refreshedPimcoreUser = PimcoreUser::getById($user->getId());

        if ($refreshedPimcoreUser === null) {
            // the user no longer exists (e.g. was deleted) - invalidate the session gracefully
            throw $this->createSessionInvalidatingException(
                $user,
                sprintf('User with ID %s was not found', $user->getId())
            );
        }

        if ($refreshedPimcoreUser->isServiceUser()) {
            // a service user never logs in interactively, so a session must not carry one
            throw $this->createSessionInvalidatingException(
                $user,
                sprintf('User with ID %s is a service user and cannot hold a session', $user->getId())
            );
        }

        if ($user->getLastPasswordReset() !== $refreshedPimcoreUser->getLastPasswordReset()) {
            // password was changed since the session was created, so we invalidate the session
            throw $this->createSessionInvalidatingException(
                $user,
                'User is valid but password was changed'
            );
        }

        if (!$refreshedPimcoreUser->isActive()) {
            // the user was deactivated since the session was created, so we invalidate the session
            throw $this->createSessionInvalidatingException(
                $user,
                sprintf('User with ID %s is not active', $user->getId())
            );
        }

        return $this->buildUser($refreshedPimcoreUser);
    }

    /**
     * A session can only be invalidated by throwing a UserNotFoundException: ContextListener
     * treats an UnsupportedUserException as "let's try the next user provider" and throws a
     * RuntimeException once the provider list is exhausted - which, in a stock installation
     * where this is the only user provider, means a 500 instead of a redirect to the login.
     */
    private function createSessionInvalidatingException(User $user, string $message): UserNotFoundException
    {
        $exception = new UserNotFoundException($message);
        $exception->setUserIdentifier($user->getUserIdentifier());

        return $exception;
    }

    protected function buildUser(PimcoreUser $pimcoreUser): User
    {
        return new User($pimcoreUser);
    }

    public function supportsClass(string $class): bool
    {
        return $class === User::class;
    }
}
