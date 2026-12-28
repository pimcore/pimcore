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

namespace Pimcore\Bundle\CoreBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;

/**
 * Adds the table holding the translated labels of the options of select and multiselect
 * classification store keys.
 *
 * An option is addressed by (`keyId`, `optionValue`, `language`), not by the entity address
 * `classificationstore_labels` uses: that table's `entityId` is a number and an option is
 * addressed by the string it writes onto the object.
 *
 * `keyId` is a real foreign key, which the polymorphic `entityId` of the label table could not be,
 * so the rows of a deleted key go with it.
 *
 * `optionValue` and `language` collate as utf8mb4_bin so that SQL compares them exactly as PHP
 * does: the option list is filtered by a strict in_array() comparison on the value
 * ({@see \Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation::applyOptionSubset()}), so
 * `Alloy` and `alloy` are two options, and under a case-insensitive collation one row would answer
 * for both and the two would collide under the primary key.
 *
 * `optionValue` is 255 characters wide. A longer value cannot be labelled; strict SQL mode is off
 * in the default connection, so the model refuses one rather than letting it be truncated onto a
 * neighbour's row.
 */
final class Version20261201120000 extends AbstractMigration
{
    private const CACHEKEY = 'system_resource_columns_';

    private const TABLE = 'classificationstore_option_labels';

    public function getDescription(): string
    {
        return 'Add the classificationstore_option_labels table';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $this->addSql(
            'CREATE TABLE `classificationstore_option_labels` ('
            . '`keyId` INT(11) UNSIGNED NOT NULL, '
            . '`optionValue` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, '
            . '`language` VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, '
            . '`label` VARCHAR(255) NULL DEFAULT NULL, '
            . 'PRIMARY KEY (`keyId`, `optionValue`, `language`), '
            . 'CONSTRAINT `FK_classificationstore_option_labels_keys` FOREIGN KEY (`keyId`)'
            . ' REFERENCES `classificationstore_keys` (`id`) ON UPDATE NO ACTION ON DELETE CASCADE'
            . ') DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci'
        );
    }

    public function postUp(Schema $schema): void
    {
        $this->resetValidTableColumnsCache(self::TABLE);
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable(self::TABLE)) {
            $this->addSql('DROP TABLE `classificationstore_option_labels`');
        }
    }

    public function postDown(Schema $schema): void
    {
        $this->resetValidTableColumnsCache(self::TABLE);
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
