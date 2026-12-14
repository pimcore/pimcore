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

namespace Pimcore\Tests\Model\Element;

use Exception;
use Pimcore;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Event\DocumentEvents;
use Pimcore\Event\Model\ElementEventInterface;
use Pimcore\Event\VersionEvents;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Page;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * An auto-save (draft) dispatches its own events instead of the update events, so listeners of the
 * update events are not triggered by drafts.
 */
class AutoSaveEventsTest extends ModelTestCase
{
    public static function elementTypeProvider(): array
    {
        return [
            'document' => ['document'],
            'object' => ['object'],
        ];
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testAutoSaveDispatchesTheAutoSaveEventsInsteadOfTheUpdateEvents(string $type): void
    {
        $element = $this->createFreshElement($type);
        $events = $this->recordEvents($type, [
            'preUpdate', 'postUpdate', 'postUpdateFailure', 'preAutoSave', 'postAutoSave', 'postAutoSaveFailure',
        ]);

        try {
            $version = $element->saveVersion(true, true, null, true);
        } finally {
            $events->stop();
        }

        $this->assertNotNull($version, 'expected an auto-save version to be saved');
        $this->assertTrue($version->isAutoSave());
        $this->assertSame(
            ['preAutoSave', 'postAutoSave'],
            $events->names(),
            'only the auto-save events must be dispatched'
        );

        foreach ($events->arguments() as $arguments) {
            $this->assertTrue($arguments['isAutoSave'], 'the auto-save events must carry isAutoSave');
            $this->assertTrue($arguments['saveVersionOnly'], 'the auto-save events must carry saveVersionOnly');
        }
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testSaveVersionDispatchesTheUpdateEventsAndNoAutoSaveEvents(string $type): void
    {
        $element = $this->createFreshElement($type);
        $events = $this->recordEvents($type, [
            'preUpdate', 'postUpdate', 'postUpdateFailure', 'preAutoSave', 'postAutoSave', 'postAutoSaveFailure',
        ]);

        try {
            $version = $element->saveVersion();
        } finally {
            $events->stop();
        }

        $this->assertNotNull($version, 'expected a version to be saved');
        $this->assertFalse($version->isAutoSave());
        $this->assertSame(['preUpdate', 'postUpdate'], $events->names(), 'only the update events must be dispatched');

        foreach ($events->arguments() as $arguments) {
            $this->assertFalse($arguments['isAutoSave'], 'the update events must carry isAutoSave = false');
            $this->assertTrue($arguments['saveVersionOnly'], 'the update events must carry saveVersionOnly');
        }
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testRegularSaveDispatchesNoAutoSaveEvents(string $type): void
    {
        $element = $this->createFreshElement($type);
        $events = $this->recordEvents($type, [
            'preUpdate', 'postUpdate', 'preAutoSave', 'postAutoSave', 'postAutoSaveFailure',
        ]);

        try {
            $element->save();
        } finally {
            $events->stop();
        }

        $this->assertSame(
            ['preUpdate', 'postUpdate'],
            $events->names(),
            'a regular save must dispatch the update events'
        );
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testCustomParametersReachTheAutoSaveEventListeners(string $type): void
    {
        $element = $this->createFreshElement($type);
        $events = $this->recordEvents($type, ['preAutoSave', 'postAutoSave']);

        try {
            $element->saveVersion(true, true, null, true, ['customParameter' => 'draft']);
        } finally {
            $events->stop();
        }

        $this->assertSame(['preAutoSave', 'postAutoSave'], $events->names());
        foreach ($events->arguments() as $arguments) {
            $this->assertSame(
                'draft',
                $arguments['customParameter'] ?? null,
                'custom parameters must reach the listeners'
            );
        }
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testFailingAutoSaveDispatchesTheAutoSaveFailureEvent(string $type): void
    {
        $element = $this->createFreshElement($type);
        $events = $this->recordEvents($type, ['postUpdateFailure', 'postAutoSaveFailure']);
        $failingListener = static function (): void {
            throw new Exception('writing the version failed');
        };
        Pimcore::getEventDispatcher()->addListener(VersionEvents::PRE_SAVE, $failingListener);

        try {
            $element->saveVersion(true, true, null, true);
            $this->fail('writing the version must fail');
        } catch (Exception $e) {
            $this->assertSame('writing the version failed', $e->getMessage());
        } finally {
            Pimcore::getEventDispatcher()->removeListener(VersionEvents::PRE_SAVE, $failingListener);
            $events->stop();
        }

        $this->assertSame(
            ['postAutoSaveFailure'],
            $events->names(),
            'only the auto-save failure event must be dispatched'
        );
        $arguments = $events->arguments()[0];
        $this->assertTrue($arguments['isAutoSave']);
        $this->assertTrue($arguments['saveVersionOnly']);
        $this->assertSame('writing the version failed', $arguments['exception']->getMessage());
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testFailingSaveVersionDispatchesTheUpdateFailureEventOnly(string $type): void
    {
        $element = $this->createFreshElement($type);
        $events = $this->recordEvents($type, ['postUpdateFailure', 'postAutoSaveFailure']);
        $failingListener = static function (): void {
            throw new Exception('writing the version failed');
        };
        Pimcore::getEventDispatcher()->addListener(VersionEvents::PRE_SAVE, $failingListener);

        try {
            $element->saveVersion();
            $this->fail('writing the version must fail');
        } catch (Exception) {
            // expected
        } finally {
            Pimcore::getEventDispatcher()->removeListener(VersionEvents::PRE_SAVE, $failingListener);
            $events->stop();
        }

        $this->assertSame(['postUpdateFailure'], $events->names());
    }

    public function testEventNamesAreDistinct(): void
    {
        $this->assertSame('pimcore.dataobject.preAutoSave', DataObjectEvents::PRE_AUTO_SAVE);
        $this->assertSame('pimcore.dataobject.postAutoSave', DataObjectEvents::POST_AUTO_SAVE);
        $this->assertSame('pimcore.dataobject.postAutoSaveFailure', DataObjectEvents::POST_AUTO_SAVE_FAILURE);
        $this->assertSame('pimcore.document.preAutoSave', DocumentEvents::PRE_AUTO_SAVE);
        $this->assertSame('pimcore.document.postAutoSave', DocumentEvents::POST_AUTO_SAVE);
        $this->assertSame('pimcore.document.postAutoSaveFailure', DocumentEvents::POST_AUTO_SAVE_FAILURE);
    }

    private function createFreshElement(string $type): Page|Concrete
    {
        $element = match ($type) {
            'document' => TestHelper::createEmptyDocumentPage(),
            'object' => TestHelper::createEmptyObject(),
        };

        $fresh = $element instanceof Concrete
            ? DataObject::getById($element->getId(), ['force' => true])
            : Document::getById($element->getId(), ['force' => true]);
        $this->assertNotNull($fresh);

        return $fresh;
    }

    /**
     * @param list<string> $eventKeys suffix of the event constants, e.g. `preAutoSave`
     */
    private function recordEvents(string $type, array $eventKeys): object
    {
        $prefix = $type === 'object' ? 'pimcore.dataobject.' : 'pimcore.document.';

        return new class($prefix, $eventKeys) {
            /** @var list<string> */
            private array $names = [];

            /** @var list<array<string, mixed>> */
            private array $arguments = [];

            /** @var array<string, callable> */
            private array $listeners = [];

            /**
             * @param list<string> $eventKeys
             */
            public function __construct(string $prefix, array $eventKeys)
            {
                foreach ($eventKeys as $key) {
                    $listener = function (ElementEventInterface $event) use ($key): void {
                        $this->names[] = $key;
                        $this->arguments[] = $event->getArguments();
                    };
                    $this->listeners[$prefix . $key] = $listener;
                    Pimcore::getEventDispatcher()->addListener($prefix . $key, $listener);
                }
            }

            public function stop(): void
            {
                foreach ($this->listeners as $eventName => $listener) {
                    Pimcore::getEventDispatcher()->removeListener($eventName, $listener);
                }
                $this->listeners = [];
            }

            /**
             * @return list<string>
             */
            public function names(): array
            {
                return $this->names;
            }

            /**
             * @return list<array<string, mixed>>
             */
            public function arguments(): array
            {
                return $this->arguments;
            }
        };
    }
}
