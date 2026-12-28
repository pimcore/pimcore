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
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\Migrations\AbstractMigration;
use Pimcore\Bundle\GenericExecutionEngineBundle\Installer;
use Pimcore\Bundle\GenericExecutionEngineBundle\Migrations\Version20261201000000;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Db;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;

/**
 * @group model.gee
 */
class JobNameMigrationTest extends ModelTestCase
{
    private const COLUMN = 'jobName';

    private const INDEX_JOBNAME_MODDATE = 'idx_gee_jobrun_jobname_moddate';

    private const INDEX_MODDATE = 'idx_gee_jobrun_moddate';

    private Connection $db;

    /**
     * @var int[]
     */
    private array $fixtureIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = Db::get();
    }

    protected function tearDown(): void
    {
        // leave the table in the installer's shape, without fixture rows
        foreach ($this->fixtureIds as $id) {
            $this->db->executeStatement(
                'DELETE FROM ' . TableConstants::JOB_RUN_TABLE . ' WHERE id = :id',
                ['id' => $id]
            );
        }
        $this->fixtureIds = [];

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

        parent::tearDown();
    }

    public function testInstallerCreatesColumnAndIndexes(): void
    {
        // runs the installer's table definition against an empty schema, so a repaired DB cannot mask a regression
        $installer = new Installer($this->db, $this->createMock(BundleInterface::class));
        $schema = new Schema();
        $method = new ReflectionMethod($installer, 'installJobRunTable');
        $method->invoke($installer, $schema);

        $table = $schema->getTable(TableConstants::JOB_RUN_TABLE);
        $this->assertTrue($table->hasColumn(self::COLUMN));
        $this->assertTrue($table->getColumn(self::COLUMN)->getNotnull() === false);
        $this->assertInstanceOf(BinaryType::class, $table->getColumn(self::COLUMN)->getType());
        $this->assertSame(1020, $table->getColumn(self::COLUMN)->getLength());
        $this->assertFalse($table->getColumn(self::COLUMN)->getFixed());
        $this->assertStringContainsString(
            'jobName VARBINARY(1020) DEFAULT NULL',
            implode(';', $this->db->getDatabasePlatform()->getCreateTableSQL($table))
        );
        $this->assertTrue($table->hasIndex(self::INDEX_JOBNAME_MODDATE));
        $this->assertSame(
            ['jobName', 'modificationDate'],
            $table->getIndex(self::INDEX_JOBNAME_MODDATE)->getColumns()
        );
        $this->assertTrue($table->hasIndex(self::INDEX_MODDATE));
        $this->assertSame(['modificationDate'], $table->getIndex(self::INDEX_MODDATE)->getColumns());
    }

    public function testUpAddsColumnIndexesAndBackfills(): void
    {
        $this->dropIndexesAndColumn();
        $plainId = $this->insertRun($this->serializedJob('A'));
        $slashId = $this->insertRun($this->serializedJob('Feed/Sync'));
        // the step carries a name as well, the job's own name must win
        $collisionId = $this->insertRun($this->serializedJob('Outer Ä Job', 'Inner step'));
        $umlautJob = $this->serializedJob('Äpfel_Import');
        $this->assertStringContainsString('"name":"\\u00c4pfel_Import"', $umlautJob);
        $umlautId = $this->insertRun($umlautJob);

        $this->runMigration('up');

        $this->assertTrue($this->columnExists());
        $this->assertTrue($this->indexExists(self::INDEX_JOBNAME_MODDATE));
        $this->assertTrue($this->indexExists(self::INDEX_MODDATE));
        $this->assertSame('varbinary(1020)', $this->columnType());
        $this->assertSame('A', $this->jobName($plainId));
        $this->assertSame('Feed/Sync', $this->jobName($slashId));
        $this->assertSame('Outer Ä Job', $this->jobName($collisionId));
        $this->assertSame('Äpfel_Import', $this->jobName($umlautId));
    }

    public function testBackfillLeavesLongAndInvalidNamesNull(): void
    {
        $this->dropIndexesAndColumn();
        $longId = $this->insertRun($this->serializedJob(str_repeat('x', 300)));
        $nullId = $this->insertRun(null);
        $garbageId = $this->insertRun('this is not json {');

        $this->runMigration('up');

        $this->assertNull($this->jobName($longId));
        $this->assertNull($this->jobName($nullId));
        $this->assertNull($this->jobName($garbageId));
    }

    public function testUpIsIdempotentOnPartialState(): void
    {
        $this->db->executeStatement(
            'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' DROP INDEX ' . self::INDEX_MODDATE
        );
        $id = $this->insertRun($this->serializedJob('Partial'));
        $this->assertNull($this->jobName($id));

        $this->runMigration('up');

        $this->assertTrue($this->indexExists(self::INDEX_MODDATE));
        $this->assertSame('Partial', $this->jobName($id));

        $migration = $this->createMigration();
        $migration->up($this->db->createSchemaManager()->introspectSchema());
        $this->assertSame([], $migration->getSql());
    }

    public function testUpOnEmptyTablePlansNoBackfill(): void
    {
        $this->dropIndexesAndColumn();

        $migration = $this->createMigration();
        $migration->up($this->db->createSchemaManager()->introspectSchema());

        foreach ($migration->getSql() as $query) {
            $this->assertStringNotContainsString('UPDATE', $query->getStatement());
        }
    }

    public function testDownRemovesColumnAndIndexes(): void
    {
        $this->runMigration('down');

        $this->assertFalse($this->columnExists());
        $this->assertFalse($this->indexExists(self::INDEX_JOBNAME_MODDATE));
        $this->assertFalse($this->indexExists(self::INDEX_MODDATE));
    }

    private function createMigration(): AbstractMigration
    {
        return new Version20261201000000($this->db, new NullLogger());
    }

    private function runMigration(string $direction): void
    {
        $migration = $this->createMigration();
        $schema = $this->db->createSchemaManager()->introspectSchema();
        $migration->$direction($schema);

        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters());
        }
    }

    /**
     * Encoded like the serializer stores a job: "/" becomes "\/" and non-ASCII characters become \uXXXX.
     */
    private function serializedJob(string $name, string $stepName = 'Probe step'): string
    {
        return (string) json_encode([
            'name' => $name,
            'steps' => [[
                'name' => $stepName,
                'messageFQCN' => 'X',
                'config' => [],
                'condition' => '',
                'selectionProcessingMode' => 'for_each',
                'state' => 'not_started',
            ]],
            'selectedElements' => [],
            'environmentData' => [],
        ]);
    }

    private function insertRun(?string $serializedJob): int
    {
        $this->db->executeStatement(
            'INSERT INTO ' . TableConstants::JOB_RUN_TABLE
            . ' (state, totalElements, processedElementsForStep, serializedJob, modificationDate)'
            . ' VALUES (:state, 0, 0, :job, :modified)',
            ['state' => 'finished', 'job' => $serializedJob, 'modified' => time()]
        );
        $id = (int) $this->db->lastInsertId();
        $this->fixtureIds[] = $id;

        return $id;
    }

    private function jobName(int $id): ?string
    {
        $value = $this->db->fetchOne(
            'SELECT jobName FROM ' . TableConstants::JOB_RUN_TABLE . ' WHERE id = :id',
            ['id' => $id]
        );

        return $value === false ? null : $value;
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

    private function columnType(): string
    {
        return strtolower((string) $this->db->fetchOne(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => TableConstants::JOB_RUN_TABLE, 'column' => self::COLUMN]
        ));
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
