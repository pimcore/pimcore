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

namespace Pimcore\Tests\Unit\GenericExecutionEngineBundle\EventSubscriber;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\EventSubscriber\JobRunJobNameWriter;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobNameColumnCheckerInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Tests\Support\Test\TestCase;
use stdClass;

class JobRunJobNameWriterTest extends TestCase
{
    public function testWritesJobNameWithBoundParameters(): void
    {
        $jobRun = $this->createJobRun('Feed/Sync', 7);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET jobName = :name WHERE id = :id',
                ['name' => 'Feed/Sync', 'id' => 7]
            );

        $this->createWriter($connection, true)->postPersist($this->createArgs($jobRun));
    }

    public function testNameOf255CharactersIsWritten(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('executeStatement');

        $this->createWriter($connection, true)
            ->postPersist($this->createArgs($this->createJobRun(str_repeat('ä', 255), 1)));
    }

    public function testNameLongerThan255IsNotWritten(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $this->createWriter($connection, true)
            ->postPersist($this->createArgs($this->createJobRun(str_repeat('ä', 256), 1)));
    }

    public function testSkipsWhenColumnMissing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $this->createWriter($connection, false)
            ->postPersist($this->createArgs($this->createJobRun('Feed/Sync', 1)));
    }

    public function testSkipsWhenJobIsMissing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $this->createWriter($connection, true)->postPersist($this->createArgs(new JobRun()));
    }

    public function testIgnoresOtherEntities(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $this->createWriter($connection, true)->postPersist($this->createArgs(new stdClass()));
    }

    private function createWriter(Connection $connection, bool $columnExists): JobRunJobNameWriter
    {
        $checker = $this->createMock(JobNameColumnCheckerInterface::class);
        $checker->method('exists')->willReturn($columnExists);

        return new JobRunJobNameWriter($connection, $checker);
    }

    private function createArgs(object $entity): PostPersistEventArgs
    {
        return new PostPersistEventArgs($entity, $this->createMock(EntityManagerInterface::class));
    }

    private function createJobRun(string $name, int $id): JobRun
    {
        $jobRun = new JobRun();
        $jobRun->setId($id);
        $jobRun->setJob(new Job($name, [new JobStep('Step', 'X', '', [])]));

        return $jobRun;
    }
}
