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

namespace Pimcore\Model\DataObject\Classificationstore\Traits;

use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Throwable;

/**
 * Shared by the five classification store configuration DAOs: a deleted entity takes its own
 * labels with it, in every language, as one unit of work with its row.
 *
 * Only the entity's own labels go. Deleting a store leaves its collections, groups, sub groups and
 * keys in place, so it leaves their labels in place too. The path that does delete those children -
 * the delete-store command, which never constructs a model - takes their labels with
 * {@see Label\Dao::deleteByStore()} instead.
 *
 * The using DAO has to use {@see IdentifierDaoTrait} as well, which carries the transaction helper.
 *
 * @internal
 */
trait LabelCleanupDaoTrait
{
    /**
     * @throws Throwable
     */
    private function deleteWithLabels(string $table, LabelEntityType $entityType): void
    {
        $this->writeAtomically(function () use ($table, $entityType): void {
            $this->deleteLabels($entityType);

            $this->db->delete($table, ['id' => $this->model->getId()]);
        });
    }

    /**
     * The same cleanup for a DAO whose delete() has more to do than deleteWithLabels() covers, and
     * which therefore owns the transaction itself: to be called from inside that unit of work, so
     * that a refused deletion leaves the labels where they were.
     *
     * An instance that was never saved carries no id and addresses no labels.
     */
    private function deleteLabels(LabelEntityType $entityType): void
    {
        $id = $this->model->getId();

        if ($id === null) {
            return;
        }

        $label = new Label();
        $label->setEntityType($entityType);
        $label->setEntityId($id);
        $label->getDao()->deleteByEntity();
    }
}
