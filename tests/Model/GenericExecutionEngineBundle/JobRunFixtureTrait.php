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
use Pimcore;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;

/**
 * Creates job runs through the repository and tracks them, so a test can remove exactly what it created.
 * The using test case has to call deleteCreatedRuns() in its tear down.
 */
trait JobRunFixtureTrait
{
    /**
     * @var int[]
     */
    private array $createdRunIds = [];

    private function createRun(
        string $name,
        int $modificationDate,
        string $state = 'finished',
        ?string $stepName = null
    ): int {
        $job = new Job($name, [new JobStep($stepName ?? 'Probe step', 'X', '', [])]);
        $jobRun = $this->getFixtureRepository()->createFromJob($job);
        $id = $jobRun->getId();
        $this->createdRunIds[] = $id;

        $this->getFixtureConnection()->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE
            . ' SET modificationDate = :modified, state = :state WHERE id = :id',
            ['modified' => $modificationDate, 'state' => $state, 'id' => $id]
        );

        return $id;
    }

    private function deleteCreatedRuns(): void
    {
        foreach ($this->createdRunIds as $id) {
            $this->getFixtureConnection()->executeStatement(
                'DELETE FROM ' . TableConstants::JOB_RUN_TABLE . ' WHERE id = :id',
                ['id' => $id]
            );
        }
        $this->createdRunIds = [];
    }

    private function getFixtureRepository(): JobRunRepositoryInterface
    {
        $container = Pimcore::getContainer();
        $container = $container->has('test.service_container') ? $container->get('test.service_container') : $container;

        return $container->get(JobRunRepositoryInterface::class);
    }

    private function getFixtureConnection(): Connection
    {
        return Pimcore\Db::get();
    }
}
