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

namespace Pimcore\Bundle\GenericExecutionEngineBundle\Maintenance;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobNameColumnCheckerInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Maintenance\TaskInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Deletes old job runs. Opt-in: nothing happens unless it is enabled and at least one limit is set.
 *
 * Only runs in a final state are ever deleted, and the newest run of every job name is always kept - the
 * Copilot treats "no run" as "never ran", so the last run of a rarely scheduled job must survive its age.
 * Runs without a job name cannot be attributed to a job and are left alone.
 *
 * @internal
 */
final class JobRunCleanupTask implements TaskInterface
{
    private const BATCH_SIZE = 1000;

    /**
     * Has to outlive a legitimate run, so a killed process cannot block the cleanup forever.
     */
    private const LOCK_TTL = 3600;

    private readonly LockInterface $lock;

    private readonly ?int $olderThanDays;

    private readonly ?int $maxEntries;

    public function __construct(
        private readonly Connection $db,
        private readonly JobNameColumnCheckerInterface $jobNameColumnChecker,
        LockFactory $lockFactory,
        private readonly LoggerInterface $genericExecutionEngineLogger,
        private readonly bool $enabled,
        ?int $olderThanDays,
        ?int $maxEntries,
    ) {
        // 0 or less means no limit, as null does; an env placeholder cannot tell them apart at compile time
        $this->olderThanDays = $olderThanDays !== null && $olderThanDays > 0 ? $olderThanDays : null;
        $this->maxEntries = $maxEntries !== null && $maxEntries > 0 ? $maxEntries : null;
        $this->lock = $lockFactory->createLock(self::class, self::LOCK_TTL);
    }

    public function execute(): void
    {
        if (!$this->enabled || ($this->olderThanDays === null && $this->maxEntries === null)) {
            return;
        }

        if (!$this->jobNameColumnChecker->exists()) {
            $this->genericExecutionEngineLogger->info(
                'Skipping the job run cleanup, the job name column does not exist yet'
            );

            return;
        }

        // maintenance tasks are not serialized, a run slower than the schedule overlaps the next one
        if (!$this->lock->acquire()) {
            $this->genericExecutionEngineLogger->info(
                'Skipping the job run cleanup, a previous run is still active'
            );

            return;
        }

        try {
            if ($this->olderThanDays !== null) {
                $this->deleteOlderThan($this->olderThanDays);
            }
            if ($this->maxEntries !== null) {
                $this->deleteExceeding($this->maxEntries);
            }
        } finally {
            $this->lock->release();
        }
    }

    private function deleteOlderThan(int $days): void
    {
        $total = $this->deleteOldestFirst(
            'AND modificationDate < :cutoff',
            ['cutoff' => time() - $days * 86400],
            null
        );

        if ($total > 0) {
            $this->genericExecutionEngineLogger->info(
                sprintf('Job run cleanup deleted %d runs older than %d days', $total, $days)
            );
        }
    }

    private function deleteExceeding(int $maxEntries): void
    {
        $count = (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . TableConstants::JOB_RUN_TABLE);
        $excess = $count - $maxEntries;
        if ($excess <= 0) {
            return;
        }

        $total = $this->deleteOldestFirst('', [], $excess);

        if ($total > 0) {
            $this->genericExecutionEngineLogger->info(
                sprintf('Job run cleanup deleted %d runs exceeding the limit of %d', $total, $maxEntries)
            );
        }
    }

    /**
     * Walks the deletable runs oldest first and deletes them, at most $maxDeletions of them (null: all).
     *
     * Keyset pagination on (modificationDate, id): rows that can never be deleted (the newest of their name)
     * are passed once instead of being read again by every batch, and each batch can seek the modificationDate index.
     * The walk starts below any real value and continues after the last selected row of each batch.
     *
     * @param string $condition additional conditions, never user input
     * @param array<string, int> $params
     */
    private function deleteOldestFirst(string $condition, array $params, ?int $maxDeletions): int
    {
        $total = 0;
        $lastModified = -1;
        $lastId = 0;

        while ($maxDeletions === null || $total < $maxDeletions) {
            $rows = $this->selectBatch(
                $condition
                . ' AND (modificationDate > :lastModified OR (modificationDate = :lastModified AND id > :lastId))'
                . ' ORDER BY modificationDate, id',
                $params + ['lastModified' => $lastModified, 'lastId' => $lastId]
            );
            if ($rows === []) {
                break;
            }

            $ids = $this->withoutNewestRuns($rows);
            if ($maxDeletions !== null) {
                // the rows are ordered oldest first, so cutting the list keeps deleting the oldest ones
                $ids = array_slice($ids, 0, $maxDeletions - $total);
            }
            $total += $this->deleteIds($ids, $this->maxModificationDate($rows, $ids));
            $this->lock->refresh();

            $last = $rows[array_key_last($rows)];
            $lastModified = (int) $last['modificationDate'];
            $lastId = (int) $last['id'];
        }

        return $total;
    }

    /**
     * Selects a batch of runs that may be deleted: in a final state and with a job name. Whether one of them
     * is the newest run of its name is decided afterwards, see withoutNewestRuns(); a subquery for it cannot
     * be planned reliably on a large table that is shrinking while the query runs.
     *
     * @param string $suffix additional conditions and the ordering, never user input
     * @param array<string, int> $params
     *
     * @return list<array{id: int|string, jobName: string, modificationDate: int|string}>
     */
    private function selectBatch(string $suffix, array $params): array
    {
        $types = ['finalStates' => ArrayParameterType::STRING, 'limit' => ParameterType::INTEGER];
        foreach ($params as $name => $value) {
            $types[$name] = ParameterType::INTEGER;
        }

        return $this->db->fetchAllAssociative(
            'SELECT id, jobName, modificationDate FROM ' . TableConstants::JOB_RUN_TABLE
            . ' WHERE state IN (:finalStates) AND jobName IS NOT NULL ' . $suffix . ' LIMIT :limit',
            $params + ['finalStates' => self::finalStates(), 'limit' => self::BATCH_SIZE],
            $types
        );
    }

    /**
     * Drops the newest run of every job name from the batch. That run is looked up in any state and
     * independent of the batch, so it is also found when it lies outside of it. The tie on the modification
     * date is broken by the id, which has to match how the last run is looked up elsewhere.
     *
     * @param list<array{id: int|string, jobName: string, modificationDate: int|string}> $rows
     *
     * @return int[]
     */
    private function withoutNewestRuns(array $rows): array
    {
        $newestIds = [];
        foreach (array_unique(array_column($rows, 'jobName')) as $jobName) {
            $newestIds[] = (int) $this->db->fetchOne(
                'SELECT id FROM ' . TableConstants::JOB_RUN_TABLE
                . ' WHERE jobName = :jobName ORDER BY modificationDate DESC, id DESC LIMIT 1',
                ['jobName' => $jobName]
            );
        }

        return array_values(array_diff(array_map('intval', array_column($rows, 'id')), $newestIds));
    }

    /**
     * The highest modification date among the selected runs that are about to be deleted.
     *
     * @param list<array{id: int|string, jobName: string, modificationDate: int|string}> $rows
     * @param int[] $ids
     */
    private function maxModificationDate(array $rows, array $ids): int
    {
        $max = 0;
        foreach ($rows as $row) {
            if (in_array((int) $row['id'], $ids, true)) {
                $max = max($max, (int) $row['modificationDate']);
            }
        }

        return $max;
    }

    /**
     * Job run workers do not take the cleanup lock and every update of a run changes its modification date, so
     * a run can have started again or become the newest of its name since it was selected. The delete repeats
     * the state and date condition atomically: a run touched since then has a newer date or is not final any
     * more, and is skipped.
     *
     * @param int[] $ids
     */
    private function deleteIds(array $ids, int $maxModificationDate): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) $this->db->executeStatement(
            'DELETE FROM ' . TableConstants::JOB_RUN_TABLE
            . ' WHERE id IN (:ids) AND state IN (:finalStates) AND modificationDate <= :maxModificationDate',
            ['ids' => $ids, 'finalStates' => self::finalStates(), 'maxModificationDate' => $maxModificationDate],
            [
                'ids' => ArrayParameterType::INTEGER,
                'finalStates' => ArrayParameterType::STRING,
                'maxModificationDate' => ParameterType::INTEGER,
            ]
        );
    }

    /**
     * @return string[]
     */
    private static function finalStates(): array
    {
        return [
            JobRunStates::FINISHED->value,
            JobRunStates::FINISHED_WITH_ERRORS->value,
            JobRunStates::FAILED->value,
            JobRunStates::CANCELLED->value,
        ];
    }
}
