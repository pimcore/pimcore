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

    public function __construct(
        private readonly Connection $db,
        private readonly JobNameColumnCheckerInterface $jobNameColumnChecker,
        LockFactory $lockFactory,
        private readonly LoggerInterface $genericExecutionEngineLogger,
        private readonly bool $enabled,
        private readonly ?int $olderThanDays,
        private readonly ?int $maxEntries,
    ) {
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
            $this->genericExecutionEngineLogger->info('Skipping the job run cleanup, a previous run is still active');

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
        $cutoff = time() - $days * 86400;
        $total = 0;
        $lastId = 0;

        // keyset pagination: old rows that can never be deleted (newest of their name, not final, no name)
        // are passed once instead of being evaluated again by every batch
        do {
            $ids = $this->selectCandidateIds(
                'AND r.modificationDate < :cutoff AND r.id > :lastId ORDER BY r.id',
                self::BATCH_SIZE,
                ['cutoff' => $cutoff, 'lastId' => $lastId],
                ['cutoff' => ParameterType::INTEGER, 'lastId' => ParameterType::INTEGER]
            );
            $total += $this->deleteIds($ids);
            $this->lock->refresh();
            $lastId = $ids === [] ? $lastId : max($ids);
        } while ($ids !== []);

        $this->genericExecutionEngineLogger->info(
            sprintf('Job run cleanup deleted %d runs older than %d days', $total, $days)
        );
    }

    private function deleteExceeding(int $maxEntries): void
    {
        $excess = (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . TableConstants::JOB_RUN_TABLE) - $maxEntries;
        $total = 0;

        while ($excess > 0) {
            $ids = $this->selectCandidateIds('ORDER BY r.modificationDate, r.id', min(self::BATCH_SIZE, $excess));
            if ($ids === []) {
                break;
            }

            $deleted = $this->deleteIds($ids);
            $total += $deleted;
            $excess -= $deleted;
            $this->lock->refresh();
        }

        $this->genericExecutionEngineLogger->info(
            sprintf('Job run cleanup deleted %d runs exceeding the limit of %d', $total, $maxEntries)
        );
    }

    /**
     * Candidates are runs in a final state that have a job name and are not the newest run of it. The tie
     * on the modification date is broken by the id, which has to match how the newest run is looked up.
     *
     * @param string $suffix additional condition and ordering, never user input
     * @param array<string, int> $params
     * @param array<string, ParameterType> $types
     *
     * @return int[]
     */
    private function selectCandidateIds(string $suffix, int $limit, array $params = [], array $types = []): array
    {
        $table = TableConstants::JOB_RUN_TABLE;

        $ids = $this->db->fetchFirstColumn(
            'SELECT r.id FROM ' . $table . ' r WHERE r.state IN (:finalStates) AND r.jobName IS NOT NULL'
            . ' AND EXISTS (SELECT 1 FROM ' . $table . ' n WHERE n.jobName = r.jobName'
            . ' AND (n.modificationDate > r.modificationDate'
            . ' OR (n.modificationDate = r.modificationDate AND n.id > r.id)))'
            . ' ' . $suffix . ' LIMIT :limit',
            $params + ['finalStates' => self::finalStates(), 'limit' => $limit],
            $types + ['finalStates' => ArrayParameterType::STRING, 'limit' => ParameterType::INTEGER]
        );

        return array_map('intval', $ids);
    }

    /**
     * @param int[] $ids
     */
    private function deleteIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) $this->db->executeStatement(
            'DELETE FROM ' . TableConstants::JOB_RUN_TABLE . ' WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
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
