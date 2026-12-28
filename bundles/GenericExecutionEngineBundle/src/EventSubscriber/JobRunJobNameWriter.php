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

namespace Pimcore\Bundle\GenericExecutionEngineBundle\EventSubscriber;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobNameColumnCheckerInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;

/**
 * Writes the name of the job into the unmapped jobName column of a freshly created job run,
 * so that the last run of a job can be found through an index instead of a scan of the serialized job.
 *
 * @internal
 */
final class JobRunJobNameWriter
{
    private const MAX_NAME_LENGTH = 255;

    public function __construct(
        private readonly Connection $db,
        private readonly JobNameColumnCheckerInterface $jobNameColumnChecker,
    ) {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();

        if (!$entity instanceof JobRun) {
            return;
        }

        if (!$this->jobNameColumnChecker->exists()) {
            return;
        }

        $name = $entity->getJobName();
        if ($name === null || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return;
        }

        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET jobName = :name WHERE id = :id',
            ['name' => $name, 'id' => $entity->getId()]
        );
    }
}
