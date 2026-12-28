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

namespace Pimcore\Tests\Model\User;

use Pimcore\Model\User;
use Pimcore\Model\User\Listing;
use Pimcore\Tests\Support\Test\ModelTestCase;
use ReflectionProperty;

class UserListingTypeTest extends ModelTestCase
{
    private ?User $user = null;

    protected function tearDown(): void
    {
        if ($this->user !== null && $this->user->getId()) {
            $this->user->delete();
        }
        $this->user = null;
        parent::tearDown();
    }

    private function createUser(): void
    {
        $this->user = new User();
        $this->user->setName('userlisting_type_test');
        $this->user->setParentId(0);
        $this->user->setPassword('x');
        $this->user->save();
    }

    public function testDefaultTypeStillFindsUsers(): void
    {
        $this->createUser();

        $listing = new Listing();
        $this->assertGreaterThanOrEqual(1, $listing->getTotalCount());
        $this->assertGreaterThanOrEqual(1, count($listing->load()));
    }

    public function testTypeWithQuoteIsTreatedAsSingleValue(): void
    {
        $this->createUser();

        $listing = new Listing();
        $property = new ReflectionProperty($listing, 'type');
        $property->setValue($listing, "x') OR (1=1) -- ");

        $this->assertSame(0, $listing->getTotalCount());
        $this->assertSame([], $listing->load());
    }
}
