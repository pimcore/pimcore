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

namespace Pimcore\Bundle\GenericExecutionEngineBundle\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Pimcore\Bundle\GenericExecutionEngineBundle\Configuration\ExecutionContextInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\CurrentMessage\CurrentMessageProviderInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Exception\JobNotFoundException;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Security\PermissionServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\LogParser;
use Pimcore\Model\Exception\NotFoundException;
use Pimcore\Translation\Translator;
use Psr\Log\LoggerInterface;

final readonly class JobRunRepository implements JobRunRepositoryInterface
{
    /**
     * Not the backslash, MySQL's default: the JSON-encoded name is full of backslashes (\/, \u00c4) that would
     * all need escaping, and a backslash in the ESCAPE clause depends on the NO_BACKSLASH_ESCAPES SQL mode.
     * "!" means the same in every mode.
     */
    private const LIKE_ESCAPE = '!';

    private JobNameColumnCheckerInterface $jobNameColumnChecker;

    public function __construct(
        private Connection $db,
        private CurrentMessageProviderInterface $currentMessageProvider,
        private EntityManagerInterface $pimcoreEntityManager,
        private ExecutionContextInterface $executionContext,
        private LoggerInterface $genericExecutionEngineLogger,
        private LogParser $logParser,
        private PermissionServiceInterface $permissionService,
        private Translator $translator,
        ?JobNameColumnCheckerInterface $jobNameColumnChecker = null,
    ) {
        $this->jobNameColumnChecker = $jobNameColumnChecker ?? new JobNameColumnChecker($db);
    }

    public function createFromJob(Job $job, ?int $ownerId = null): JobRun
    {
        $jobRun = new JobRun($ownerId);

        $jobRun->setJob($job);

        $this->pimcoreEntityManager->persist($jobRun);
        $this->pimcoreEntityManager->flush();

        return $jobRun;
    }

    public function update(JobRun $jobRun): JobRun
    {
        $this->pimcoreEntityManager->persist($jobRun);
        $this->pimcoreEntityManager->flush();

        return $jobRun;
    }

    /**
     * @throws Exception
     * @throws ORMException
     *
     * @internal
     */
    public function updateLogLocalizedWithDomain(
        JobRun $jobRun,
        string $message,
        array $params = [],
        bool $updateCurrentMessage = true,
        string $defaultLocale = 'en',
        string $domain = 'admin'
    ): void {
        if ($updateCurrentMessage) {
            $jobRun->setCurrentMessageLocalized(
                $this->currentMessageProvider->getTranslationMessages($message, $params, $domain)
            );
            $this->update($jobRun);
        }

        $translatedMessage = $this->translator->trans($message, $params, $domain, $defaultLocale);
        $this->updateLog($jobRun, $translatedMessage);
    }

    /**
     * @throws Exception|ORMException
     */
    public function updateLogLocalized(
        JobRun $jobRun,
        string $message,
        array $params = [],
        bool $updateCurrentMessage = true,
        string $defaultLocale = 'en'
    ): void {
        $domain = $this->executionContext->getTranslationDomain($jobRun->getExecutionContext());

        $this->updateLogLocalizedWithDomain(
            $jobRun,
            $message,
            $params,
            $updateCurrentMessage,
            $defaultLocale,
            $domain
        );
    }

    /**
     * @throws Exception
     * @throws ORMException
     */
    public function updateLog(JobRun $jobRun, string $message): void
    {
        $this->db->executeStatement(
            'UPDATE ' .
            TableConstants::JOB_RUN_TABLE .
            ' SET log = CONCAT(COALESCE(log, \'\'), :message) WHERE id = :id',
            [
                'id' => $jobRun->getId(),
                'message' => $this->logParser->formatEntry(new DateTimeImmutable(), $message),
            ]
        );

        $this->genericExecutionEngineLogger->info("[JobRun {$jobRun->getId()}]: " . $message);

        $this->pimcoreEntityManager->refresh($jobRun);
    }

    /**
     * @throws ORMException
     */
    public function getJobRunById(
        int $id,
        bool $forceReload = false,
        ?int $ownerId = null,
        array $criteria = []
    ): JobRun {
        $params = array_merge($criteria, ['id' => $id]);
        $params = $this->setOwnerId($params, $ownerId);

        $jobRun = $this->pimcoreEntityManager->getRepository(JobRun::class)->findOneBy($params);
        if (!$jobRun) {
            throw new NotFoundException("JobRun with id $id not found.");
        }

        if ($forceReload) {
            $this->pimcoreEntityManager->refresh($jobRun);
        }

        return $jobRun;

    }

    /**
     * Get all job runs by user id. If user has permission to see all job runs, all job runs will be returned.
     *
     * @return JobRun[]
     *
     */
    public function getJobRunsByUserId(
        ?int $ownerId = null,
        array $orderBy = [],
        int $limit = 100,
        int $offset = 0,
        ?string $executionContext = null,
        array $criteria = []
    ): array {
        $params = $this->setOwnerId($criteria, $ownerId);
        $params = $this->setExecutionContext($params, $executionContext);

        return $this->pimcoreEntityManager->getRepository(JobRun::class)->findBy(
            $params,
            $orderBy,
            $limit,
            $offset
        );
    }

    public function getTotalCount(?int $ownerId = null, ?string $executionContext = null, array $criteria = []): int
    {
        $params = $this->setOwnerId($criteria, $ownerId);
        $params = $this->setExecutionContext($params, $executionContext);

        return $this->pimcoreEntityManager
            ->getRepository(JobRun::class)
            ->count($params);
    }

    public function getRunningJobsByUserId(
        int $ownerId,
        array $orderBy = [],
        int $limit = 10,
        ?string $executionContext = null,
        int $offset = 0,
        array $criteria = []
    ): array {
        $params = $this->setOwnerId($criteria, $ownerId);
        $params = $this->setExecutionContext($params, $executionContext);
        $params['state'] = JobRunStates::RUNNING;

        return $this->getJobRunsByUserId(
            ownerId: $ownerId,
            orderBy: $orderBy,
            limit: $limit,
            executionContext: $executionContext,
            offset: $offset,
            criteria: $params
        );
    }

    public function getLastJobRunByName(string $name): ?JobRun
    {
        // a name that is not valid UTF-8 encodes to false and matches nothing
        $pattern = '{"name":' . $this->escapeLike((string) json_encode($name)) . ',%';
        // the runs without a jobName are read first: while the backfill moves rows from NULL to named, a run
        // missed here has been named already and is found by the query below, so it never drops out of sight
        $latest = $this->findLatestBySerializedJob($pattern);

        if ($this->jobNameColumnChecker->exists()) {
            $named = $this->db->fetchAssociative(
                'SELECT id, modificationDate FROM ' . TableConstants::JOB_RUN_TABLE
                . ' WHERE jobName = :name ORDER BY modificationDate DESC, id DESC LIMIT 1',
                ['name' => $name]
            );

            // runs created before the column existed (or with a name too long for it) have no jobName
            $latest = $this->newerOf($named === false ? null : $named, $latest);
        }

        if ($latest === null) {
            return null;
        }

        return $this->pimcoreEntityManager->find(JobRun::class, (int) $latest['id']);
    }

    /**
     * @throws Exception|ORMException
     */
    public function updateSelectedElements(JobRun $jobRun, array $selectedElements): void
    {
        $job = $jobRun->getJob();
        if (!$job) {
            throw new JobNotFoundException('Job not found for JobRun with id: ' . $jobRun->getId());
        }
        $currentlySelectedElements = $job->getSelectedElements();
        $job->setSelectedElements($selectedElements);
        $this->update($jobRun);
        $this->updateLogLocalizedWithDomain(
            $jobRun,
            'gee_updated_selected_elements',
            [
                '%fromCount%' => count($currentlySelectedElements),
                '%toCount%' => count($selectedElements),
            ]
        );
    }

    private function setExecutionContext(array $params, ?string $executionContext): array
    {
        if ($executionContext) {
            $params['executionContext'] = $executionContext;
        }

        return $params;
    }

    private function setOwnerId(array $params, ?int $ownerId): array
    {
        if ($ownerId !== null && !$this->permissionService->isAllowedToSeeAllJobRuns()) {
            $params['ownerId'] = $ownerId;
        }

        return $params;
    }

    /**
     * @return array{id: int|string, modificationDate: int|string}|null
     */
    private function findLatestBySerializedJob(string $pattern): ?array
    {
        $where = $this->jobNameColumnChecker->exists() ? 'jobName IS NULL AND ' : '';

        $row = $this->db->fetchAssociative(
            'SELECT id, modificationDate FROM ' . TableConstants::JOB_RUN_TABLE
            . ' WHERE ' . $where . 'serializedJob LIKE :pattern ESCAPE ' . $this->db->quote(self::LIKE_ESCAPE)
            . ' ORDER BY modificationDate DESC, id DESC LIMIT 1',
            ['pattern' => $pattern]
        );

        return $row === false ? null : $row;
    }

    /**
     * @param array{id: int|string, modificationDate: int|string}|null $first
     * @param array{id: int|string, modificationDate: int|string}|null $second
     *
     * @return array{id: int|string, modificationDate: int|string}|null
     */
    private function newerOf(?array $first, ?array $second): ?array
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }

        $firstKey = [(int) $first['modificationDate'], (int) $first['id']];
        $secondKey = [(int) $second['modificationDate'], (int) $second['id']];

        return $firstKey > $secondKey ? $first : $second;
    }

    private function escapeLike(string $value): string
    {
        $escape = self::LIKE_ESCAPE;

        return str_replace([$escape, '%', '_'], [$escape . $escape, $escape . '%', $escape . '_'], $value);
    }
}
