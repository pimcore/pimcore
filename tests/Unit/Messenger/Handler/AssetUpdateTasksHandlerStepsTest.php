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

namespace Pimcore\Tests\Unit\Messenger\Handler;

use Closure;
use Doctrine\Persistence\ConnectionRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Asset\Processing\AbstractAssetProcessingStep;
use Pimcore\Asset\Processing\AssetProcessingContext;
use Pimcore\Asset\Processing\AssetProcessingStepInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Messenger\Handler\AssetUpdateTasksHandler;
use Pimcore\Model\Asset;
use Pimcore\Model\Version;
use Pimcore\Tests\Support\Test\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The order in which the update task runs its steps, the single save in between and what happens when a step fails.
 */
class AssetUpdateTasksHandlerStepsTest extends TestCase
{
    private const ASSET_ID = 987654322;

    /**
     * @var list<string>
     */
    private array $log = [];

    private LockFactory $lockFactory;

    private LongRunningHelper $longRunningHelper;

    protected function setUp(): void
    {
        parent::setUp();

        Version::enable();
        $this->log = [];
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->longRunningHelper = new LongRunningHelper($this->createMock(ConnectionRegistry::class));
    }

    protected function tearDown(): void
    {
        Version::enable();
        RuntimeCache::getInstance()->offsetUnset($this->assetCacheKey());

        parent::tearDown();
    }

    public function testSettingsOfAllStepsAreSavedTogetherInOneSave(): void
    {
        $processed = $this->createDocument();
        $current = $this->createDocument();
        $current->expects(self::once())->method('save');

        $first = $this->step('first', compute: static function (AssetProcessingContext $context): void {
            $context->getAsset()->setCustomSetting('settingOfFirst', 'a');
            $context->computed('settingOfFirst');
            $context->requestSave();
        });
        $second = $this->step('second', compute: static function (AssetProcessingContext $context): void {
            $context->getAsset()->setCustomSetting('settingOfSecond', 'b');
            $context->computed('settingOfSecond');
        });

        $this->handle($processed, $current, [$first, $second]);

        self::assertSame('a', $current->getCustomSetting('settingOfFirst'));
        self::assertSame('b', $current->getCustomSetting('settingOfSecond'));
        self::assertSame(
            ['first:compute', 'second:compute', 'first:afterPersist', 'second:afterPersist'],
            $this->log,
            'every step computes before the save, every step works on the saved asset after it, in the given order'
        );
    }

    public function testAssetIsNotSavedWhenNoStepAsksForIt(): void
    {
        $processed = $this->createDocument();
        $current = $this->createDocument();
        $current->expects(self::never())->method('save');
        $processed->expects(self::never())->method('save');

        $this->handle($processed, $current, [$this->step('only')]);

        self::assertSame(['only:compute', 'only:afterPersist'], $this->log);
    }

    public function testStepsReceiveTheSavedAssetAfterThePersist(): void
    {
        $processed = $this->createDocument();
        $current = $this->createDocument();
        $seen = null;

        $step = $this->step('only', after: static function (AssetProcessingContext $context) use (&$seen): void {
            $seen = $context->getCurrentAsset();
        });

        $this->handle($processed, $current, [$step]);

        self::assertSame($current, $seen);
    }

    public function testStepsThatDoNotSupportTheAssetAreNotCalled(): void
    {
        $processed = $this->createDocument();

        $this->handle($processed, $processed, [
            $this->step('foreign', supports: false),
            $this->step('own'),
        ]);

        self::assertSame(['own:compute', 'own:afterPersist'], $this->log);
    }

    public function testFailingStepDoesNotKeepTheOthersFromRunningAndSaving(): void
    {
        $processed = $this->createDocument();
        $current = $this->createDocument();
        $current->expects(self::once())->method('save');

        $failing = $this->step('failing', compute: static function (): void {
            throw new RuntimeException('step failed');
        });
        $healthy = $this->step('healthy', compute: static function (AssetProcessingContext $context): void {
            $context->getAsset()->setCustomSetting('computedByHealthyStep', true);
            $context->computed('computedByHealthyStep');
            $context->requestSave();
        });

        try {
            $this->handle($processed, $current, [$failing, $healthy]);
            self::fail('The failure of a step must reach the message handling, so that the message is retried');
        } catch (RuntimeException $e) {
            self::assertSame('step failed', $e->getMessage());
        }

        self::assertTrue($current->getCustomSetting('computedByHealthyStep'));
        self::assertSame(
            ['failing:compute', 'healthy:compute', 'failing:afterPersist', 'healthy:afterPersist'],
            $this->log
        );
    }

    public function testFirstFailureIsTheOneThatIsRethrown(): void
    {
        $processed = $this->createDocument();
        $throwing = static fn (string $message): Closure => static function () use ($message): void {
            throw new RuntimeException($message);
        };

        try {
            $this->handle($processed, $processed, [
                $this->step('a', compute: $throwing('first failure')),
                $this->step('b', compute: $throwing('second failure')),
                $this->step('c', after: $throwing('third failure')),
            ]);
            self::fail('expected the failure of the first step');
        } catch (RuntimeException $e) {
            self::assertSame('first failure', $e->getMessage());
        }
    }

    public function testFailureAfterThePersistIsRethrownAfterTheOtherSteps(): void
    {
        $processed = $this->createDocument();

        try {
            $this->handle($processed, $processed, [
                $this->step('failing', after: static function (): void {
                    throw new RuntimeException('after persist failed');
                }),
                $this->step('healthy'),
            ]);
            self::fail('expected the failure of the step');
        } catch (RuntimeException $e) {
            self::assertSame('after persist failed', $e->getMessage());
        }

        self::assertContains('healthy:afterPersist', $this->log);
    }

    public function testNothingRunsAfterThePersistWhenTheAssetWasDeletedMeanwhile(): void
    {
        $processed = $this->createDocument();

        $step = $this->step('only', compute: static function (AssetProcessingContext $context): void {
            $context->requestSave();
        });

        $this->handle($processed, null, [$step]);

        self::assertSame(['only:compute'], $this->log);
    }

    public function testNothingRunsAfterThePersistWhenTheAssetWasReplacedByAnotherType(): void
    {
        $processed = $this->createDocument();
        $replacement = $this->getMockBuilder(Asset\Image::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $replacement->method('getId')->willReturn(self::ASSET_ID);

        $this->handle($processed, $replacement, [$this->step('only')]);

        self::assertSame(['only:compute'], $this->log);
    }

    public function testTemporaryFilesAreRemovedWhenAStepFails(): void
    {
        $processed = $this->createDocument();
        $temporaryFile = tempnam(sys_get_temp_dir(), 'pimcore-asset-steps-test');
        self::assertNotFalse($temporaryFile);
        $this->longRunningHelper->addTmpFilePath($temporaryFile);

        try {
            $this->handle($processed, $processed, [$this->step('failing', compute: static function (): void {
                throw new RuntimeException('step failed');
            })]);
        } catch (RuntimeException) {
        }

        self::assertFileDoesNotExist($temporaryFile);
    }

    /**
     * @param list<AssetProcessingStepInterface> $steps
     */
    private function handle(Asset\Document $processed, ?Asset $current, array $steps): void
    {
        $handler = new class($current, $this->longRunningHelper, $this->lockFactory, $steps) extends AssetUpdateTasksHandler {
            /**
             * @param list<AssetProcessingStepInterface> $steps
             */
            public function __construct(
                private readonly ?Asset $current,
                LongRunningHelper $longRunningHelper,
                LockFactory $lockFactory,
                array $steps
            ) {
                parent::__construct(new NullLogger(), $longRunningHelper, $lockFactory, $steps);
            }

            protected function loadCurrentState(int $id): ?Asset
            {
                return $this->current;
            }
        };
        $handler(new AssetUpdateTasksMessage((int) $processed->getId()));
    }

    private function step(
        string $name,
        ?Closure $compute = null,
        ?Closure $after = null,
        bool $supports = true,
    ): AssetProcessingStepInterface {
        $log = &$this->log;

        return new class($name, $compute, $after, $supports, $log) extends AbstractAssetProcessingStep {
            /**
             * @param list<string> $log
             */
            public function __construct(
                private readonly string $name,
                private readonly ?Closure $compute,
                private readonly ?Closure $after,
                private readonly bool $supports,
                private array &$log,
            ) {
            }

            public function supports(Asset $asset): bool
            {
                return $this->supports;
            }

            public function compute(AssetProcessingContext $context): void
            {
                $this->log[] = $this->name . ':compute';
                if ($this->compute) {
                    ($this->compute)($context);
                }
            }

            public function afterPersist(AssetProcessingContext $context): void
            {
                $this->log[] = $this->name . ':afterPersist';
                if ($this->after) {
                    ($this->after)($context);
                }
            }
        };
    }

    /**
     * @return Asset\Document&MockObject
     */
    private function createDocument(): Asset\Document
    {
        $document = $this->getMockBuilder(Asset\Document::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getRealFullPath', 'markFieldDirty', 'save'])
            ->getMock();

        $document->method('getId')->willReturn(self::ASSET_ID);
        $document->method('getRealFullPath')->willReturn('/test.pdf');

        // the handler loads the asset it processes from the runtime cache; the first document created by a test is it
        if (!RuntimeCache::isRegistered($this->assetCacheKey())) {
            RuntimeCache::set($this->assetCacheKey(), $document);
        }

        return $document;
    }

    private function assetCacheKey(): string
    {
        return (new ReflectionMethod(Asset::class, 'getCacheKey'))->invoke(null, self::ASSET_ID);
    }
}
