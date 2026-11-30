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

namespace Pimcore\Tests\Model\GenericExecutionEngineBundle;

use Doctrine\DBAL\Connection;
use Pimcore\Bundle\GenericExecutionEngineBundle\Maintenance\JobRunCleanupTask;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobNameColumnChecker;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobNameColumnCheckerInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Db;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @group model.gee
 */
class JobRunCleanupTaskTest extends ModelTestCase
{
    use JobRunFixtureTrait;

    private const DAY = 86400;

    private Connection $db;

    private LockFactory $lockFactory;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = Db::get();
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->now = time();
    }

    protected function tearDown(): void
    {
        $this->deleteCreatedRuns();

        parent::tearDown();
    }

    public function testDisabledDeletesNothing(): void
    {
        $old = $this->createRun('Dis_A', $this->daysAgo(40));
        $this->createRun('Dis_A', $this->daysAgo(1));

        $this->createTask(enabled: false, olderThanDays: 30, maxEntries: 1)->execute();

        $this->assertTrue($this->exists($old));
    }

    public function testNoLimitsDeletesNothing(): void
    {
        $old = $this->createRun('NoLimit_A', $this->daysAgo(400));
        $this->createRun('NoLimit_A', $this->daysAgo(1));

        $this->createTask(enabled: true, olderThanDays: null, maxEntries: null)->execute();

        $this->assertTrue($this->exists($old));
    }

    public function testZeroLimitsBehaveLikeNoLimit(): void
    {
        $old = $this->createRun('Zero_A', $this->daysAgo(400));
        $this->createRun('Zero_A', $this->daysAgo(1));

        $this->createTask(enabled: true, olderThanDays: 0, maxEntries: 0)->execute();

        $this->assertTrue($this->exists($old));
    }

    public function testKeepsOnlyNewestWhenSeveralRunsOfANameAreInOneBatch(): void
    {
        $old = [];
        for ($i = 0; $i < 4; $i++) {
            $old[] = $this->createRun('Batch_A', $this->daysAgo(90 - $i));
        }
        $newest = $this->createRun('Batch_A', $this->daysAgo(60));

        $this->createTask(olderThanDays: 30)->execute();

        foreach ($old as $id) {
            $this->assertFalse($this->exists($id));
        }
        $this->assertTrue($this->exists($newest));
    }

    public function testDeletesOlderRunsWhenTheNewestRunIsOutsideTheCutoff(): void
    {
        $older = $this->createRun('Outside_A', $this->daysAgo(90));
        $newest = $this->createRun('Outside_A', $this->daysAgo(2));

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertFalse($this->exists($older));
        $this->assertTrue($this->exists($newest));
    }

    public function testDeletesFinishedRunsOlderThanLimit(): void
    {
        $old = $this->createRun('Age_A', $this->daysAgo(40));
        $recent = $this->createRun('Age_A', $this->daysAgo(1));

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertFalse($this->exists($old));
        $this->assertTrue($this->exists($recent));
    }

    public function testDeletesEveryFinalState(): void
    {
        $ids = [];
        foreach (['finished', 'finished_with_errors', 'failed', 'cancelled'] as $state) {
            $ids[] = $this->createRun('Final_A', $this->daysAgo(40), $state);
        }
        $newest = $this->createRun('Final_A', $this->daysAgo(1));

        $this->createTask(olderThanDays: 30)->execute();

        foreach ($ids as $id) {
            $this->assertFalse($this->exists($id));
        }
        $this->assertTrue($this->exists($newest));
    }

    public function testKeepsNewestRunPerNameEvenIfOld(): void
    {
        $only = $this->createRun('Yearly', $this->daysAgo(300));

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertTrue($this->exists($only));
    }

    public function testKeepsNewestRunPerNameEvenIfRunning(): void
    {
        $old = $this->createRun('Run_B', $this->daysAgo(40));
        $running = $this->createRun('Run_B', $this->daysAgo(35), 'running');

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertFalse($this->exists($old));
        $this->assertTrue($this->exists($running));
    }

    public function testNeverDeletesNonFinalStates(): void
    {
        $running = $this->createRun('NonFinal_C', $this->daysAgo(40), 'running');
        $notStarted = $this->createRun('NonFinal_C', $this->daysAgo(40), 'not_started');
        $this->createRun('NonFinal_C', $this->daysAgo(1));

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertTrue($this->exists($running));
        $this->assertTrue($this->exists($notStarted));
    }

    public function testSkipsRowsWithoutJobName(): void
    {
        $nameless = $this->createRun('Nameless', $this->daysAgo(40));
        $this->createRun('Nameless', $this->daysAgo(1));
        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET jobName = NULL WHERE id = :id',
            ['id' => $nameless]
        );

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertTrue($this->exists($nameless));
    }

    public function testMaxEntriesDeletesOldestCandidates(): void
    {
        $dRuns = [];
        for ($days = 10; $days >= 1; $days--) {
            $dRuns[$days] = $this->createRun('Max_D', $this->daysAgo($days));
        }
        $eRun = $this->createRun('Max_E', $this->daysAgo(20));

        // the table can hold rows of other tests' fixtures, so the limit is relative to what is there
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . TableConstants::JOB_RUN_TABLE);
        $this->createTask(olderThanDays: null, maxEntries: $total - 6)->execute();

        for ($days = 10; $days >= 5; $days--) {
            $this->assertFalse($this->exists($dRuns[$days]), "Max_D @{$days}d should be deleted");
        }
        for ($days = 4; $days >= 1; $days--) {
            $this->assertTrue($this->exists($dRuns[$days]), "Max_D @{$days}d should be kept");
        }
        $this->assertTrue($this->exists($eRun));
    }

    public function testMaxEntriesStopsWhenNoCandidateIsLeft(): void
    {
        $only = $this->createRun('Max_Only', $this->daysAgo(10));

        $this->createTask(olderThanDays: null, maxEntries: 1)->execute();

        $this->assertTrue($this->exists($only));
    }

    public function testSameSecondKeepsHigherId(): void
    {
        $date = $this->daysAgo(1);
        $lower = $this->createRun('Tie_A', $date);
        $higher = $this->createRun('Tie_A', $date);

        $this->createTask(olderThanDays: null, maxEntries: 1)->execute();
        $this->assertFalse($this->exists($lower));
        $this->assertTrue($this->exists($higher));
    }

    public function testSameSecondKeepsHigherIdForAgeLimit(): void
    {
        $date = $this->daysAgo(60);
        $lower = $this->createRun('TieAge_A', $date);
        $higher = $this->createRun('TieAge_A', $date);

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertFalse($this->exists($lower));
        $this->assertTrue($this->exists($higher));
    }

    public function testAgePassReachesDeletableRunsBehindUndeletableOnes(): void
    {
        $running = $this->createRun('Page_A', $this->daysAgo(90), 'running');
        $nameless = $this->createRun('Page_B', $this->daysAgo(90));
        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET jobName = NULL WHERE id = :id',
            ['id' => $nameless]
        );
        $deletable = [];
        for ($i = 0; $i < 3; $i++) {
            $deletable[] = $this->createRun('Page_C', $this->daysAgo(80 - $i));
        }
        $newest = $this->createRun('Page_C', $this->daysAgo(1));

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertTrue($this->exists($running));
        $this->assertTrue($this->exists($nameless));
        $this->assertTrue($this->exists($newest));
        foreach ($deletable as $id) {
            $this->assertFalse($this->exists($id));
        }
    }

    public function testDeleteRechecksStateAndModificationDateOfSelectedRuns(): void
    {
        $selectedDate = $this->daysAgo(60);
        $untouched = $this->createRun('Recheck_A', $selectedDate);
        $nowRunning = $this->createRun('Recheck_A', $selectedDate);
        $touched = $this->createRun('Recheck_A', $selectedDate);
        // the runs changed after they were selected
        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET state = :state WHERE id = :id',
            ['state' => 'running', 'id' => $nowRunning]
        );
        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET modificationDate = :modified WHERE id = :id',
            ['modified' => $this->daysAgo(1), 'id' => $touched]
        );

        $deleted = $this->invokeDeleteIds(
            $this->createTask(olderThanDays: 30),
            [$untouched, $nowRunning, $touched],
            $selectedDate
        );

        $this->assertSame(1, $deleted);
        $this->assertFalse($this->exists($untouched));
        $this->assertTrue($this->exists($nowRunning));
        $this->assertTrue($this->exists($touched));
    }

    public function testCascadesErrorLog(): void
    {
        $old = $this->createRun('Cascade_A', $this->daysAgo(40));
        $this->createRun('Cascade_A', $this->daysAgo(1));
        $this->db->executeStatement(
            'INSERT INTO ' . TableConstants::ERROR_LOG_TABLE
            . ' (jobRunId, stepNumber, elementId, errorMessage) VALUES (:id, 1, NULL, :message)',
            ['id' => $old, 'message' => 'boom']
        );

        $this->createTask(olderThanDays: 30)->execute();

        $this->assertSame(
            0,
            (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM ' . TableConstants::ERROR_LOG_TABLE . ' WHERE jobRunId = :id',
                ['id' => $old]
            )
        );
    }

    public function testSkipsWhenLockHeld(): void
    {
        $old = $this->createRun('Lock_A', $this->daysAgo(40));
        $this->createRun('Lock_A', $this->daysAgo(1));

        $lock = $this->lockFactory->createLock(JobRunCleanupTask::class);
        $this->assertTrue($lock->acquire());

        try {
            $this->createTask(olderThanDays: 30)->execute();
            $this->assertTrue($this->exists($old));
        } finally {
            $lock->release();
        }

        $this->createTask(olderThanDays: 30)->execute();
        $this->assertFalse($this->exists($old));
    }

    public function testSkipsWhenColumnMissing(): void
    {
        $old = $this->createRun('NoCol_A', $this->daysAgo(40));
        $this->createRun('NoCol_A', $this->daysAgo(1));

        $checker = new class () implements JobNameColumnCheckerInterface {
            public function exists(): bool
            {
                return false;
            }
        };
        $this->createTask(olderThanDays: 30, checker: $checker)->execute();

        $this->assertTrue($this->exists($old));
    }

    private function createTask(
        bool $enabled = true,
        ?int $olderThanDays = null,
        ?int $maxEntries = null,
        ?JobNameColumnCheckerInterface $checker = null
    ): JobRunCleanupTask {
        return new JobRunCleanupTask(
            $this->db,
            $checker ?? new JobNameColumnChecker($this->db),
            $this->lockFactory,
            new NullLogger(),
            $enabled,
            $olderThanDays,
            $maxEntries
        );
    }

    /**
     * @param int[] $ids
     */
    private function invokeDeleteIds(JobRunCleanupTask $task, array $ids, int $maxModificationDate): int
    {
        $method = new ReflectionMethod($task, 'deleteIds');

        return $method->invoke($task, $ids, $maxModificationDate);
    }

    private function daysAgo(int $days): int
    {
        return $this->now - $days * self::DAY;
    }

    private function exists(int $id): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM ' . TableConstants::JOB_RUN_TABLE . ' WHERE id = :id',
            ['id' => $id]
        );
    }
}
