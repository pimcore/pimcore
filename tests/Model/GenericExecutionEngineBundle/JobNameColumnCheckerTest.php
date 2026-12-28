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
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobNameColumnChecker;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Db;
use Pimcore\Tests\Support\Test\ModelTestCase;

/**
 * @group model.gee
 */
class JobNameColumnCheckerTest extends ModelTestCase
{
    private const COLUMN = 'jobName';

    private Connection $db;

    private bool $columnExistedInitially;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = Db::get();
        $this->columnExistedInitially = $this->columnExists();
    }

    protected function tearDown(): void
    {
        // leave the table as it was found
        if ($this->columnExistedInitially) {
            $this->ensureColumn();
        } else {
            $this->dropColumn();
        }

        parent::tearDown();
    }

    public function testExistsAfterInstall(): void
    {
        $this->assertTrue((new JobNameColumnChecker($this->db))->exists());
    }

    public function testExistsReturnsTrueWhenColumnIsPresent(): void
    {
        $this->ensureColumn();

        $this->assertTrue((new JobNameColumnChecker($this->db))->exists());
    }

    public function testMissingColumnReturnsFalse(): void
    {
        $this->dropColumn();

        $this->assertFalse((new JobNameColumnChecker($this->db))->exists());
    }

    public function testResultIsMemoized(): void
    {
        $this->ensureColumn();
        $checker = new JobNameColumnChecker($this->db);
        $this->assertTrue($checker->exists());

        $this->dropColumn();

        $this->assertTrue($checker->exists());
    }

    private function columnExists(): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => TableConstants::JOB_RUN_TABLE, 'column' => self::COLUMN]
        );
    }

    private function ensureColumn(): void
    {
        if (!$this->columnExists()) {
            $this->db->executeStatement(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE
                . ' ADD COLUMN ' . self::COLUMN . ' VARBINARY(1020) NULL DEFAULT NULL'
            );
        }
    }

    private function dropColumn(): void
    {
        if ($this->columnExists()) {
            $this->db->executeStatement(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' DROP COLUMN ' . self::COLUMN
            );
        }
    }
}
