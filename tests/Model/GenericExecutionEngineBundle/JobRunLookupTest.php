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
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Pimcore;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\EventSubscriber\JobRunJobNameWriter;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobNameColumnChecker;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepository;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Db;
use Pimcore\Tests\Support\Test\ModelTestCase;
use ReflectionClass;

/**
 * @group model.gee
 */
class JobRunLookupTest extends ModelTestCase
{
    use JobRunFixtureTrait;

    private const COLUMN = 'jobName';

    private const INDEX_JOBNAME_MODDATE = 'idx_gee_jobrun_jobname_moddate';

    private const INDEX_MODDATE = 'idx_gee_jobrun_moddate';

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = Db::get();
    }

    protected function tearDown(): void
    {
        $this->deleteCreatedRuns();
        $this->restoreInstallerShape();

        parent::tearDown();
    }

    public function testFindsRunByExactName(): void
    {
        $this->createRun('Sched_01', 100);
        $newest = $this->createRun('Sched_01', 200);

        $this->assertSame($newest, $this->lookupId('Sched_01'));
    }

    public function testStepNameDoesNotMatch(): void
    {
        $this->createRun('Collision_A', 200, 'finished', 'Collision_B');
        $own = $this->createRun('Collision_B', 100);

        $this->assertSame($own, $this->lookupId('Collision_B'));
    }

    public function testUnderscoreIsNotAWildcard(): void
    {
        $this->createRun('MTOXMark', 200);
        $own = $this->createRun('MTO_Mark', 100);

        $this->assertSame($own, $this->lookupId('MTO_Mark'));
    }

    public function testEscapedNamesAreFound(): void
    {
        $slash = $this->createRun('Feed/Sync', 100);
        $umlaut = $this->createRun('Äpfel_Import', 100);

        $this->assertSame($slash, $this->lookupId('Feed/Sync'));
        $this->assertSame($umlaut, $this->lookupId('Äpfel_Import'));
    }

    public function testEscapedNamesWithoutJobNameAreFoundThroughTheFallback(): void
    {
        $slash = $this->createRun('Feed/Sync', 100);
        $umlaut = $this->createRun('Äpfel_Import', 100);
        $this->clearJobName($slash);
        $this->clearJobName($umlaut);

        $this->assertSame($slash, $this->lookupId('Feed/Sync'));
        $this->assertSame($umlaut, $this->lookupId('Äpfel_Import'));
    }

    public function testEscapedNamesAreFoundWithoutColumn(): void
    {
        $slash = $this->createRun('Feed/Sync', 100);
        $umlaut = $this->createRun('Äpfel_Import', 100);
        $this->dropIndexesAndColumn();

        $repository = $this->createRepository(new JobNameColumnChecker($this->db));

        $this->assertSame($slash, $repository->getLastJobRunByName('Feed/Sync')?->getId());
        $this->assertSame($umlaut, $repository->getLastJobRunByName('Äpfel_Import')?->getId());
    }

    public function testAccentAndCaseVariantsAreDistinct(): void
    {
        $own = $this->createRun('Äpfel_Import', 100);
        $this->createRun('Apfel_Import', 200);
        $this->createRun('apfel_import', 300);

        $this->assertSame($own, $this->lookupId('Äpfel_Import'));
    }

    public function testTrailingSpaceIsDistinct(): void
    {
        $own = $this->createRun('Export', 100);
        $this->createRun('Export ', 200);

        $this->assertSame($own, $this->lookupId('Export'));
    }

    public function testNullRowNewerThanNamedRowWins(): void
    {
        $this->createRun('X', 100);
        $orphan = $this->createRun('X', 200);
        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET jobName = NULL WHERE id = :id',
            ['id' => $orphan]
        );

        $this->assertSame($orphan, $this->lookupId('X'));
    }

    public function testNamedRowNewerThanNullRowWins(): void
    {
        $named = $this->createRun('X', 200);
        $orphan = $this->createRun('X', 100);
        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET jobName = NULL WHERE id = :id',
            ['id' => $orphan]
        );

        $this->assertSame($named, $this->lookupId('X'));
    }

    public function testSameSecondHigherIdWins(): void
    {
        $this->createRun('X', 100);
        $higher = $this->createRun('X', 100);

        $this->assertSame($higher, $this->lookupId('X'));
    }

    public function testUnknownNameReturnsNull(): void
    {
        $this->createRun('Known', 100);

        $this->assertNull($this->getFixtureRepository()->getLastJobRunByName('Unknown'));
    }

    public function testLookupWithoutColumnUsesLegacyQuery(): void
    {
        $this->createRun('Sched_01', 100);
        $newest = $this->createRun('Sched_01', 200);
        $this->createRun('SchedX01', 300);
        $this->dropIndexesAndColumn();

        $repository = $this->createRepository(new JobNameColumnChecker($this->db));

        $this->assertSame($newest, $repository->getLastJobRunByName('Sched_01')?->getId());
    }

    public function testCreateRunWithoutColumnDoesNotFail(): void
    {
        $id = $this->createRun('Feed/Sync', 100);
        $jobRun = $this->getEntityManager()->find(JobRun::class, $id);
        $this->assertInstanceOf(JobRun::class, $jobRun);
        $this->dropIndexesAndColumn();

        $writer = new JobRunJobNameWriter($this->db, new JobNameColumnChecker($this->db));
        $writer->postPersist(new PostPersistEventArgs($jobRun, $this->getEntityManager()));

        $this->assertFalse($this->columnExists());
    }

    public function testJobNameIsWrittenOnCreate(): void
    {
        $id = $this->createRun('Feed/Sync', 100);

        $this->assertSame('Feed/Sync', $this->storedJobName($id));
    }

    public function testJobNameWithMultibyteCharactersIsWritten(): void
    {
        $id = $this->createRun('Äpfel_Import', 100);

        $this->assertSame('Äpfel_Import', $this->storedJobName($id));
    }

    /**
     * Leaves the run as one created before the column existed; its serializedJob is what the serializer stored.
     */
    private function clearJobName(int $id): void
    {
        $this->db->executeStatement(
            'UPDATE ' . TableConstants::JOB_RUN_TABLE . ' SET jobName = NULL WHERE id = :id',
            ['id' => $id]
        );
    }

    private function lookupId(string $name): ?int
    {
        return $this->getFixtureRepository()->getLastJobRunByName($name)?->getId();
    }

    /**
     * Builds a repository with the container's collaborators and the given (fresh) column checker.
     */
    private function createRepository(JobNameColumnChecker $checker): JobRunRepository
    {
        $existing = $this->getFixtureRepository();
        $arguments = [];
        foreach ((new ReflectionClass($existing))->getProperties() as $property) {
            $arguments[$property->getName()] = $property->getValue($existing);
        }
        $arguments['jobNameColumnChecker'] = $checker;

        return new JobRunRepository(...$arguments);
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return Pimcore::getContainer()->get('doctrine.orm.default_entity_manager');
    }

    private function storedJobName(int $id): ?string
    {
        $value = $this->db->fetchOne(
            'SELECT jobName FROM ' . TableConstants::JOB_RUN_TABLE . ' WHERE id = :id',
            ['id' => $id]
        );

        return $value === false ? null : $value;
    }

    private function restoreInstallerShape(): void
    {
        if (!$this->columnExists()) {
            $this->db->executeStatement(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE
                . ' ADD COLUMN ' . self::COLUMN . ' VARBINARY(1020) NULL DEFAULT NULL'
            );
        }
        if (!$this->indexExists(self::INDEX_JOBNAME_MODDATE)) {
            $this->db->executeStatement(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE
                . ' ADD INDEX ' . self::INDEX_JOBNAME_MODDATE . ' (jobName, modificationDate)'
            );
        }
        if (!$this->indexExists(self::INDEX_MODDATE)) {
            $this->db->executeStatement(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE
                . ' ADD INDEX ' . self::INDEX_MODDATE . ' (modificationDate)'
            );
        }
    }

    private function dropIndexesAndColumn(): void
    {
        foreach ([self::INDEX_JOBNAME_MODDATE, self::INDEX_MODDATE] as $index) {
            if ($this->indexExists($index)) {
                $this->db->executeStatement(
                    'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' DROP INDEX ' . $index
                );
            }
        }
        if ($this->columnExists()) {
            $this->db->executeStatement(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' DROP COLUMN ' . self::COLUMN
            );
        }
    }

    private function columnExists(): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => TableConstants::JOB_RUN_TABLE, 'column' => self::COLUMN]
        );
    }

    private function indexExists(string $index): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = :table AND INDEX_NAME = :index',
            ['table' => TableConstants::JOB_RUN_TABLE, 'index' => $index]
        );
    }
}
