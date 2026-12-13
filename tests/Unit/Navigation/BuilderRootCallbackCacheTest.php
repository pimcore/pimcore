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

namespace Pimcore\Tests\Unit\Navigation;

use Codeception\Test\Unit;
use Pimcore\Cache;
use Pimcore\Http\RequestHelper;
use Pimcore\Model\Document;
use Pimcore\Navigation\Builder;
use Pimcore\Navigation\Container;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;

class BuilderRootCallbackCacheTest extends Unit
{
    protected function tearDown(): void
    {
        Cache::clearTags(['navigation']);
        Cache::getHandler()->removeClearedTags(['navigation']);
        parent::tearDown();
    }

    private function navigation(string $cacheName, ?callable $rootCallback): Container
    {
        $root = new Document\Page();
        $root->setId(9100);

        $builder = new Builder(new RequestHelper(new RequestStack(), new RequestContext()));

        $params = ['root' => $root, 'cache' => $cacheName, 'markActiveTrail' => false];
        if ($rootCallback !== null) {
            $params['rootCallback'] = $rootCallback;
        }

        return $builder->getNavigation($params);
    }

    public function testRootCallbackResultIsNotServedToCallsWithoutIt(): void
    {
        $name = 'rootcb_' . uniqid();

        $withFirst = $this->navigation($name, function (Container $c) {
            $c->addPage(['uri' => '/first', 'label' => 'first']);
        });
        $this->assertCount(1, $withFirst);

        $without = $this->navigation($name, null);
        $this->assertCount(0, $without);
    }

    public function testDifferentRootCallbacksDoNotShareCacheEntry(): void
    {
        $name = 'rootcb_' . uniqid();

        $a = $this->navigation($name, function (Container $c) {
            $c->addPage(['uri' => '/a', 'label' => 'a']);
        });
        $b = $this->navigation($name, function (Container $c) {
            $c->addPage(['uri' => '/b', 'label' => 'b']);
        });

        $this->assertCount(1, $a);
        $this->assertCount(1, $b);
        $bPages = array_values($b->getPages());
        $this->assertSame('b', $bPages[0]->getLabel());

        $this->assertCount(0, $this->navigation($name, null));
    }

    public function testEntryWrittenUnderLegacyKeyIsNotServed(): void
    {
        $name = 'rootcb_' . uniqid();

        // the key as built before the fix, without any version component
        $legacyKey = 'nav_' . md5(serialize(['root_id__9100', null, Document\Page::class, 'custom__' . $name]));
        $wasEnabled = Cache::isEnabled();
        Cache::enable();

        $poisoned = new Container();
        $poisoned->addPage(['uri' => '/legacy', 'label' => 'legacy']);
        $this->assertTrue(Cache::save($poisoned, $legacyKey, ['output', 'navigation'], null, 999, true), "save returned false, enabled=" . var_export(Cache::isEnabled(), true));
        $this->assertInstanceOf(Container::class, Cache::load($legacyKey), "seeding the cache must work");

        try {
            $this->assertCount(0, $this->navigation($name, null));
        } finally {
            if (!$wasEnabled) {
                Cache::disable();
            }
        }
    }
}
