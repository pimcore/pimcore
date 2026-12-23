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

namespace Pimcore\Tests\Unit\Asset\StorageQueue;

use Codeception\Test\Unit;
use League\Flysystem\Config;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Pimcore\Asset\StorageQueue\QueueAwareStorageAdapter;
use Pimcore\Asset\StorageQueue\StorageOperation;
use Pimcore\Asset\StorageQueue\StorageOperationQueueProcessor;
use Pimcore\Asset\StorageQueue\StorageOperationType;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Renaming or moving a subfolder BELOW a pending folder move: the subfolder is covered by an
 * ancestor row's target, which repointMoves() does not follow, so it needs a row of its own.
 * Each test runs the adapter and the processor end to end on a backend without directory rename.
 */
class NestedMoveBelowPendingMoveTest extends Unit
{
    private string $tmpDir;

    private InMemoryStorageOperationQueueRepository $repository;

    private NonRenamingAdapterDecorator $inner;

    private QueueAwareStorageAdapter $adapter;

    protected function _before(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/queue-nested-move-test-' . uniqid();
        mkdir($this->tmpDir, 0777, true);
        $this->repository = new InMemoryStorageOperationQueueRepository();
        $this->inner = new NonRenamingAdapterDecorator(new LocalFilesystemAdapter($this->tmpDir));
        $this->adapter = new QueueAwareStorageAdapter($this->inner, $this->repository, 'asset');
    }

    protected function _after(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    /**
     * Writes a file and backdates it, so it counts as pre-cutoff content of a move queued now.
     */
    private function seed(string $path, string $contents): void
    {
        $this->inner->write($path, $contents, new Config());
        touch($this->tmpDir . '/' . $path, time() - 100);
    }

    private function drainQueue(?int $onlyId = null, ?FilesystemAdapter $drainedAdapter = null): void
    {
        $adapters = new class($drainedAdapter ?? $this->inner) implements ContainerInterface {
            public function __construct(private readonly FilesystemAdapter $adapter)
            {
            }

            public function get(string $id): FilesystemAdapter
            {
                return $this->adapter;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        (new StorageOperationQueueProcessor($adapters, $this->repository, new NullLogger()))->process($onlyId);
    }

    /**
     * @return list<string>
     */
    private function physicalFiles(): array
    {
        $files = [];
        foreach ($this->inner->listContents('', true) as $item) {
            if ($item->isFile()) {
                $files[] = $item->path();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function queuedMoves(): array
    {
        $rows = array_map(
            static fn ($operation) => $operation->getSourcePrefix() . '->' . $operation->getTargetPrefix(),
            $this->repository->all()
        );
        sort($rows);

        return $rows;
    }

    public function testRenamedSubfolderStaysReadableAndLandsUnderItsNewName(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('A/other/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());

        $this->adapter->move('B/sub', 'B/sub2', new Config());

        $this->assertSame(['A->B', 'A/sub->B/sub2'], $this->queuedMoves(), 'the subfolder is carved out with a row of its own');
        $this->assertSame('x', $this->adapter->read('B/sub2/x.jpg'), 'readable while the parent move is pending');
        $this->assertSame('y', $this->adapter->read('B/other/y.jpg'));

        $this->drainQueue();

        $this->assertSame(['B/other/y.jpg', 'B/sub2/x.jpg'], $this->physicalFiles(), 'nothing is stranded under the old subfolder name');
        $this->assertSame('x', $this->adapter->read('B/sub2/x.jpg'));
        $this->assertSame([], $this->queuedMoves());
    }

    public function testSubfolderMovedWithinTheSameParent(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('A/other/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());

        $this->adapter->move('B/sub', 'B/other/sub', new Config());

        $this->assertSame('x', $this->adapter->read('B/other/sub/x.jpg'));

        $this->drainQueue();

        $this->assertSame(['B/other/sub/x.jpg', 'B/other/y.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testSubfolderMovedOutOfThePendingTarget(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('A/other/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());

        $this->adapter->move('B/sub', 'Z/sub', new Config());

        $this->assertSame('x', $this->adapter->read('Z/sub/x.jpg'));

        $this->drainQueue();

        $this->assertSame(['B/other/y.jpg', 'Z/sub/x.jpg'], $this->physicalFiles());
    }

    public function testSubfolderRenamedTwiceKeepsASingleCarveOut(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());

        $this->adapter->move('B/sub', 'B/sub2', new Config());
        $this->adapter->move('B/sub2', 'B/sub3', new Config());

        $this->assertSame(['A->B', 'A/sub->B/sub3'], $this->queuedMoves());
        $this->assertSame('x', $this->adapter->read('B/sub3/x.jpg'));

        $this->drainQueue();

        $this->assertSame(['B/sub3/x.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testSubfolderRenamedBackToItsOriginalName(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());

        $this->adapter->move('B/sub', 'B/sub2', new Config());
        $this->adapter->move('B/sub2', 'B/sub', new Config());

        $this->assertSame('x', $this->adapter->read('B/sub/x.jpg'));

        $this->drainQueue();

        $this->assertSame(['B/sub/x.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testRenamedSubfolderFollowsALaterMoveOfItsParent(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('A/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'B/sub2', new Config());

        $this->adapter->move('B', 'C', new Config());

        $this->assertSame(['A->C', 'A/sub->C/sub2'], $this->queuedMoves(), 'both rows are repointed');
        $this->assertSame('x', $this->adapter->read('C/sub2/x.jpg'));
        $this->assertSame('y', $this->adapter->read('C/y.jpg'));

        $this->drainQueue();

        $this->assertSame(['C/sub2/x.jpg', 'C/y.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testNestedSubfoldersCarvedOutInTurn(): void
    {
        $this->seed('A/p/q/x.jpg', 'x');
        $this->seed('A/p/z.jpg', 'z');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/p/q', 'B/p/q2', new Config());
        $this->adapter->move('B/p', 'B/p2', new Config());

        $this->assertSame('x', $this->adapter->read('B/p2/q2/x.jpg'));
        $this->assertSame('z', $this->adapter->read('B/p2/z.jpg'));

        $this->drainQueue();

        $this->assertSame(['B/p2/q2/x.jpg', 'B/p2/z.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testContentWrittenIntoTheRenamedSubfolderWhilePendingSurvivesTheDrain(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'B/sub2', new Config());

        $this->adapter->write('B/sub2/new.jpg', 'new', new Config());
        $this->drainQueue();

        $this->assertSame(['B/sub2/new.jpg', 'B/sub2/x.jpg'], $this->physicalFiles());
        $this->assertSame('new', $this->adapter->read('B/sub2/new.jpg'));
    }

    public function testDrainingTheParentRowAloneLeavesTheCarvedOutContentForItsOwnRow(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('A/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'B/sub2', new Config());
        $parentRowId = $this->repository->all()[0]->getId();

        $this->drainQueue($parentRowId);

        $this->assertSame(['A/sub/x.jpg', 'B/y.jpg'], $this->physicalFiles(), 'the parent row must not carry the carved-out content to B/sub');
        $this->assertSame('x', $this->adapter->read('B/sub2/x.jpg'), 'still readable through the nested row');

        $this->drainQueue();

        $this->assertSame(['B/sub2/x.jpg', 'B/y.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testRenameOutsideAnyPendingMoveQueuesOnlyItsOwnRow(): void
    {
        $this->seed('A/x.jpg', 'x');
        $this->seed('Other/sub/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());

        $this->adapter->move('Other/sub', 'Other/sub2', new Config());

        $this->assertSame(['A->B', 'Other/sub->Other/sub2'], $this->queuedMoves(), 'literal content queues its own row, no carve-out');

        $this->drainQueue();

        $this->assertSame(['B/x.jpg', 'Other/sub2/y.jpg'], $this->physicalFiles());
    }

    public function testRenamingARenamedBackSubfolderAgainDoesNotQueueADuplicate(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'B/sub2', new Config());
        $this->adapter->move('B/sub2', 'B/sub', new Config());

        $this->adapter->move('B/sub', 'B/sub2', new Config());

        $this->assertSame(['A->B', 'A/sub->B/sub2'], $this->queuedMoves(), 'one carve-out per physical subtree');

        $this->drainQueue();

        $this->assertSame(['B/sub2/x.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testCarveOutQueuedWhileTheParentIsDrainingIsHonoured(): void
    {
        $this->seed('A/a1.jpg', 'a1');
        $this->seed('A/a2.jpg', 'a2');
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());

        // the processor ticks once at the row boundary and then at every listing entry (interval
        // 1): carve the subfolder out between the first two ticks, after the drain has started
        $ticks = 0;
        $heartbeat = function () use (&$ticks): void {
            if (++$ticks === 2) {
                $this->adapter->move('B/sub', 'B/sub2', new Config());
            }
        };
        $adapters = new class($this->inner) implements ContainerInterface {
            public function __construct(private readonly FilesystemAdapter $adapter)
            {
            }

            public function get(string $id): FilesystemAdapter
            {
                return $this->adapter;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $processor = new StorageOperationQueueProcessor($adapters, $this->repository, new NullLogger(), 1);

        $processor->process(null, null, $heartbeat);
        $processor->process();

        $this->assertSame(['B/a1.jpg', 'B/a2.jpg', 'B/sub2/x.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testMoveOfAReusedSourceNamespaceIsNotTreatedAsACarveOut(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        usleep(2000);
        // the old location is free again: new content appears under A/sub and that folder is
        // moved away - an ordinary move queued AFTER A -> B, not a carve-out of it
        $this->adapter->write('A/sub/new.jpg', 'new', new Config());
        $this->adapter->move('A/sub', 'Z', new Config());

        $this->drainQueue();

        $files = $this->physicalFiles();
        $this->assertContains('B/sub/x.jpg', $files, 'the earlier move still carries its own content to B');
        $this->assertNotContains('Z/x.jpg', $files, 'and the later move does not take it');
    }

    public function testCarveOutQueuedBetweenRefreshesRelocatesWhatTheParentAlreadyCopied(): void
    {
        $this->seed('A/a1.jpg', 'a1');
        $this->seed('A/a2.jpg', 'a2');
        $this->seed('A/sub/x.jpg', 'x');
        $hooked = new AfterFirstCopyAdapterDecorator($this->inner, function (): void {
            // lands inside the first refresh interval (default 100 entries), so no refresh sees it
            $this->adapter->move('B/sub', 'B/sub2', new Config());
        });
        $this->adapter = new QueueAwareStorageAdapter($hooked, $this->repository, 'asset');
        $this->adapter->move('A', 'B', new Config());

        $this->drainQueue(null, $hooked);
        $this->drainQueue(null, $hooked);

        $this->assertSame(['B/a1.jpg', 'B/a2.jpg', 'B/sub2/x.jpg'], $this->physicalFiles());
        $this->assertSame('x', $this->adapter->read('B/sub2/x.jpg'));
        $this->assertSame([], $this->queuedMoves());
    }

    public function testTheOldPathNoLongerResolvesThroughTheAncestorRow(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'B/sub2', new Config());

        $this->assertFalse($this->adapter->fileExists('B/sub/x.jpg'));
        $this->assertFalse($this->adapter->directoryExists('B/sub'));
        $listed = [];
        foreach ($this->adapter->listContents('B', true) as $item) {
            if ($item->isFile()) {
                $listed[] = $item->path();
            }
        }
        $this->assertSame(['B/sub2/x.jpg'], $listed, 'listed once, under its new name only');
    }

    public function testRecreatingAndDeletingAFileAtTheOldPathLeavesTheRenamedOneAlone(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'B/sub2', new Config());

        $this->adapter->write('B/sub/x.jpg', 'new', new Config());
        $this->adapter->delete('B/sub/x.jpg');

        $this->assertSame('x', $this->adapter->read('B/sub2/x.jpg'), 'the carved-out file was not cleaned up as a stale candidate');

        $this->drainQueue();

        $this->assertSame(['B/sub2/x.jpg'], $this->physicalFiles());
    }

    public function testSubfolderWithLiteralAndMappedContentIsCarvedOutAsAWhole(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        // a literal write into the pending target: B/sub now exists literally AND through A -> B
        $this->adapter->write('B/sub/new.jpg', 'new', new Config());
        touch($this->tmpDir . '/B/sub/new.jpg', time() - 50); // not in the second of the row below

        $this->adapter->move('B/sub', 'Z', new Config());

        $this->assertSame('x', $this->adapter->read('Z/x.jpg'), 'the mapped content follows the move at once');
        $this->assertSame('new', $this->adapter->read('Z/new.jpg'));

        $this->drainQueue();
        $this->drainQueue();

        $this->assertSame(['Z/new.jpg', 'Z/x.jpg'], $this->physicalFiles(), 'nothing is stranded at B/sub');
        $this->assertSame([], $this->queuedMoves());
    }

    public function testLiteralContentWinsASameNameConflictWithTheCarvedOutContent(): void
    {
        $this->seed('A/sub/x.jpg', 'old');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->write('B/sub/x.jpg', 'fresh', new Config());
        touch($this->tmpDir . '/B/sub/x.jpg', time() - 50); // not in the second of the row below

        $this->adapter->move('B/sub', 'Z', new Config());
        $this->drainQueue();
        $this->drainQueue();

        $this->assertSame('fresh', $this->adapter->read('Z/x.jpg'));
        $this->assertSame(['Z/x.jpg'], $this->physicalFiles());
    }

    public function testDeletingARenamedSubfolderDoesNotLetTheParentResurrectIt(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('A/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'Z', new Config());

        $this->adapter->deleteDirectory('Z');

        $this->drainQueue();
        $this->drainQueue();

        $this->assertSame(['B/y.jpg'], $this->physicalFiles(), 'the deleted file does not reappear at B/sub');
        $this->assertSame([], $this->queuedMoves());
    }

    public function testDeletingTheAncestorTargetKeepsTheCarvedOutSubfolder(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('A/y.jpg', 'y');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'Z', new Config());

        // A -> B becomes a Delete of A while the carve-out A/sub -> Z is still pending
        $this->adapter->deleteDirectory('B');

        $this->assertSame('x', $this->adapter->read('Z/x.jpg'), 'the carved-out subfolder survives the delete of its former parent');

        $this->drainQueue();
        $this->drainQueue();

        $this->assertSame(['Z/x.jpg'], $this->physicalFiles(), 'the deleted part is gone, the carved-out part arrived');
        $this->assertSame([], $this->queuedMoves());
    }

    public function testEveryMappedSourceOfAMixedSubfolderIsCarvedOutAgain(): void
    {
        $this->seed('A/sub/n/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->write('B/sub/n/new.jpg', 'new', new Config());
        touch($this->tmpDir . '/B/sub/n/new.jpg', time() - 50); // not in the second of the rows below
        $this->adapter->move('B/sub', 'Z', new Config());

        // Z/n is covered by two rows now: the literal B/sub -> Z and the carve-out A/sub -> Z
        $this->adapter->move('Z/n', 'Y', new Config());

        $this->assertSame('x', $this->adapter->read('Y/x.jpg'), 'the mapped part follows the second move too');
        $this->assertSame('new', $this->adapter->read('Y/new.jpg'));

        $this->drainQueue();
        $this->drainQueue();

        $this->assertSame(['Y/new.jpg', 'Y/x.jpg'], $this->physicalFiles());
        $this->assertSame([], $this->queuedMoves());
    }

    public function testRenameAwayAndBackWhileTheParentDrainsKeepsTheCopiedFiles(): void
    {
        $this->seed('A/a1.jpg', 'a1');
        $this->seed('A/sub/x.jpg', 'x');
        $hooked = new AfterFirstCopyAdapterDecorator($this->inner, function (): void {
            $this->adapter->move('B/sub', 'Z', new Config());
            $this->adapter->move('Z', 'B/sub', new Config());
        });
        $this->adapter = new QueueAwareStorageAdapter($hooked, $this->repository, 'asset');
        $this->adapter->move('A', 'B', new Config());

        $this->drainQueue(null, $hooked);
        $this->drainQueue(null, $hooked);

        $this->assertSame(['B/a1.jpg', 'B/sub/x.jpg'], $this->physicalFiles(), 'the file the parent copied to B/sub is not deleted');
        $this->assertSame('x', $this->adapter->read('B/sub/x.jpg'));
    }

    public function testACarveOutDoesNotRepointRowsThatOnlyTargetItsPhysicalSource(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->seed('C/c.jpg', 'c');
        $this->adapter->move('A', 'B', new Config());
        // the vacated logical namespace A/sub is reused by an unrelated, still pending move
        $this->adapter->move('C', 'A/sub', new Config());

        $this->adapter->move('B/sub', 'Z', new Config());

        $this->assertSame(['A->B', 'A/sub->Z', 'C->A/sub'], $this->queuedMoves(), 'C -> A/sub is left alone');
        $this->assertSame('c', $this->adapter->read('A/sub/c.jpg'), 'the reused namespace still resolves to its own content');
        $this->assertSame('x', $this->adapter->read('Z/x.jpg'));

        sleep(2); // the queue is processed later than it was written, so a copy lands after the cutoff
        $this->drainQueue();
        $this->drainQueue();

        $this->assertSame(['A/sub/c.jpg', 'Z/x.jpg'], $this->physicalFiles(), 'the carve-out does not take what C -> A/sub materialized');
        $this->assertSame('c', $this->adapter->read('A/sub/c.jpg'));
    }

    public function testALaterMoveOfTheSameSubfolderIsNotSuppressedByAnIndependentRowWithTheSameEnds(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        usleep(2000);
        // an independent, later row on the reused physical namespace: A/sub -> Z
        $this->adapter->write('A/sub/new.jpg', 'new', new Config());
        $this->adapter->move('A/sub', 'Z', new Config());

        // now the still readable logical B/sub is moved to the same destination
        $this->adapter->move('B/sub', 'Z', new Config());

        $this->assertSame('x', $this->adapter->read('Z/x.jpg'), 'the original content follows the later move');
        $this->drainQueue();
        $this->drainQueue();
        $this->assertContains('Z/x.jpg', $this->physicalFiles());
        $this->assertNotContains('B/sub/x.jpg', $this->physicalFiles(), 'and is not carried to B/sub by the parent');
    }

    public function testACarveOutQueuedDuringTheCompletionListingIsHonoured(): void
    {
        $this->seed('A/sub/x.jpg', 'x');
        $this->adapter->move('A', 'B', new Config());
        // post-cutoff content stays at the source, so the completion listing has 100+ entries and ticks
        for ($i = 0; $i < 105; $i++) {
            $path = sprintf('A/keep%03d.jpg', $i);
            $this->inner->write($path, 'k', new Config());
            touch($this->tmpDir . '/' . $path, time() + 100);
        }

        // ticks: row boundary, copy-loop refresh at entry 100, completion listing at entry 100
        $ticks = 0;
        $heartbeat = function () use (&$ticks): void {
            if (++$ticks === 3) {
                $this->adapter->move('B/sub', 'B/sub2', new Config());
            }
        };
        $adapters = new class($this->inner) implements ContainerInterface {
            public function __construct(private readonly FilesystemAdapter $adapter)
            {
            }

            public function get(string $id): FilesystemAdapter
            {
                return $this->adapter;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $processor = new StorageOperationQueueProcessor($adapters, $this->repository, new NullLogger());

        $processor->process(null, 3600, $heartbeat);
        $processor->process();

        $files = $this->physicalFiles();
        $this->assertContains('B/sub2/x.jpg', $files);
        $this->assertNotContains('B/sub/x.jpg', $files, 'nothing is left under the old subfolder name');
    }

    public function testWritingIntoTheReusedSourceOfADeletedCarveOutDoesNotResurrectIt(): void
    {
        $this->seed('A/sub/x.jpg', 'old');
        $this->adapter->move('A', 'B', new Config());
        $this->adapter->move('B/sub', 'Z', new Config());
        $this->adapter->deleteDirectory('Z'); // the carve-out becomes a Delete row

        $this->adapter->write('A/sub/x.jpg', 'fresh', new Config());

        $this->assertNotContains('B/sub/x.jpg', $this->physicalFiles(), 'the deleted original is not materialized through A -> B');
        $this->assertSame('fresh', $this->adapter->read('A/sub/x.jpg'));
    }

    public function testCarveOutIsReconciledBeforeADeletedAncestorDropsTheTrackedCopies(): void
    {
        $this->seed('A/sub/x1.jpg', 'x1');
        $this->seed('A/sub/x2.jpg', 'x2');
        $parentCreatedAt = null;
        $this->adapter->move('A', 'B', new Config());
        $parentCreatedAt = $this->repository->all()[0]->getCreatedAt();

        // once the first file has been drained: a carve-out is queued and the ancestor's target
        // is deleted (the move row becomes a Delete) before the processor's next refresh
        $done = false;
        $heartbeat = function () use (&$done, $parentCreatedAt): void {
            if ($done || !array_filter($this->physicalFiles(), static fn (string $f) => str_starts_with($f, 'B/sub/'))) {
                return;
            }
            $done = true;
            $this->repository->add(new StorageOperation(
                null, 'asset', StorageOperationType::Move, 'A/sub', 'Z', $parentCreatedAt
            ), false);
            $this->adapter->deleteDirectory('B');
        };
        $adapters = new class($this->inner) implements ContainerInterface {
            public function __construct(private readonly FilesystemAdapter $adapter)
            {
            }

            public function get(string $id): FilesystemAdapter
            {
                return $this->adapter;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $processor = new StorageOperationQueueProcessor($adapters, $this->repository, new NullLogger(), 1);

        $processor->process(null, 3600, $heartbeat);
        $processor->process();
        $processor->process();

        $this->assertTrue($done, 'the interleaving was exercised');
        $this->assertSame(['Z/x1.jpg', 'Z/x2.jpg'], $this->physicalFiles(), 'neither file is lost');
    }
}
