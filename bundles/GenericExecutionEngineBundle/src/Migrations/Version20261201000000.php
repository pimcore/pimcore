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

namespace Pimcore\Bundle\GenericExecutionEngineBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Constants\TableConstants;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Migrations\BundleAwareMigration;

/**
 * Adds the unmapped jobName column plus its indexes to the job run table, so the last run of a job can be
 * found by an index seek instead of a LIKE over the serialized job.
 *
 * @internal
 */
final class Version20261201000000 extends BundleAwareMigration
{
    private const CACHEKEY = 'system_resource_columns_';

    private const COLUMN = 'jobName';

    private const INDEX_JOBNAME_MODDATE = 'idx_gee_jobrun_jobname_moddate';

    private const INDEX_MODDATE = 'idx_gee_jobrun_moddate';

    private const BACKFILL_BATCH_SIZE = 10000;

    public function getDescription(): string
    {
        return 'Add the jobName column and its indexes to the generic execution engine job run table';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    protected function getBundleName(): string
    {
        return 'PimcoreGenericExecutionEngineBundle';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable(TableConstants::JOB_RUN_TABLE)) {
            return;
        }

        $table = $schema->getTable(TableConstants::JOB_RUN_TABLE);
        $columnExists = $table->hasColumn(self::COLUMN);

        if (!$columnExists) {
            $this->addSql(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE
                . ' ADD COLUMN ' . self::COLUMN . ' VARBINARY(1020) NULL DEFAULT NULL'
            );
        }

        $this->planBackfill($columnExists);

        if (!$table->hasIndex(self::INDEX_JOBNAME_MODDATE)) {
            $this->addSql(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' ADD INDEX ' . self::INDEX_JOBNAME_MODDATE
                . ' (' . self::COLUMN . ', modificationDate), ALGORITHM=INPLACE, LOCK=NONE'
            );
        }
        if (!$table->hasIndex(self::INDEX_MODDATE)) {
            $this->addSql(
                'ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' ADD INDEX ' . self::INDEX_MODDATE
                . ' (modificationDate), ALGORITHM=INPLACE, LOCK=NONE'
            );
        }

        $this->resetValidTableColumnsCache(TableConstants::JOB_RUN_TABLE);
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable(TableConstants::JOB_RUN_TABLE)) {
            return;
        }

        $table = $schema->getTable(TableConstants::JOB_RUN_TABLE);

        // the indexes first, dropping the column alone would leave a shortened composite index behind
        foreach ([self::INDEX_JOBNAME_MODDATE, self::INDEX_MODDATE] as $index) {
            if ($table->hasIndex($index)) {
                $this->addSql('ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' DROP INDEX ' . $index);
            }
        }
        if ($table->hasColumn(self::COLUMN)) {
            $this->addSql('ALTER TABLE ' . TableConstants::JOB_RUN_TABLE . ' DROP COLUMN ' . self::COLUMN);
        }

        $this->resetValidTableColumnsCache(TableConstants::JOB_RUN_TABLE);
    }

    /**
     * addSql() statements only run after up() returns. Without the column there is no "jobName IS NULL" to
     * query yet, so the id range then spans the whole table.
     */
    private function planBackfill(bool $columnExists): void
    {
        $sql = 'SELECT MIN(id) AS minId, MAX(id) AS maxId FROM ' . TableConstants::JOB_RUN_TABLE;
        if ($columnExists) {
            $sql .= ' WHERE ' . self::COLUMN . ' IS NULL';
        }

        $range = $this->connection->fetchAssociative($sql);
        if (!is_array($range) || $range['minId'] === null) {
            return;
        }

        // CASE evaluates lazily, SQL does not guarantee AND short-circuiting
        // and MySQL 8 raises on JSON_EXTRACT of invalid JSON
        $name = "CASE WHEN JSON_VALID(serializedJob) THEN JSON_UNQUOTE(JSON_EXTRACT(serializedJob, '$.name')) END";
        $update = 'UPDATE ' . TableConstants::JOB_RUN_TABLE
            . ' SET ' . self::COLUMN . ' = ' . $name
            . ' WHERE id BETWEEN :from AND :to AND ' . self::COLUMN . ' IS NULL'
            . ' AND CHAR_LENGTH(' . $name . ') <= 255';

        $maxId = (int) $range['maxId'];
        for ($from = (int) $range['minId']; $from <= $maxId; $from += self::BACKFILL_BATCH_SIZE) {
            $this->addSql($update, ['from' => $from, 'to' => min($from + self::BACKFILL_BATCH_SIZE - 1, $maxId)]);
        }
    }

    private function resetValidTableColumnsCache(string $table): void
    {
        $cacheKey = self::CACHEKEY . $table;
        if (RuntimeCache::isRegistered($cacheKey)) {
            RuntimeCache::getInstance()->offsetUnset($cacheKey);
        }
        Cache::clearTags(['system', 'resource']);
    }
}
