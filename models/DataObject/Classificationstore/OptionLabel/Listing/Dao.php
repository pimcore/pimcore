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

namespace Pimcore\Model\DataObject\Classificationstore\OptionLabel\Listing;

use Exception;
use Pimcore\Model;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel\Dao as OptionLabelDao;

/**
 * @internal
 *
 * @property \Pimcore\Model\DataObject\Classificationstore\OptionLabel\Listing $model
 */
class Dao extends Model\Listing\Dao\AbstractDao
{
    /**
     * @return OptionLabel[]
     */
    public function load(): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . OptionLabelDao::TABLE_NAME_OPTION_LABELS
            . $this->getCondition() . $this->getOrder() . $this->getOffsetLimit(),
            $this->model->getConditionVariables(),
            $this->model->getConditionVariableTypes()
        );

        $optionLabels = [];

        foreach ($rows as $row) {
            $optionLabel = new OptionLabel();
            $optionLabel->getDao()->assignRowToModel($row);

            $optionLabels[] = $optionLabel;
        }

        $this->model->setList($optionLabels);

        return $optionLabels;
    }

    public function getTotalCount(): int
    {
        try {
            return (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM ' . OptionLabelDao::TABLE_NAME_OPTION_LABELS . ' ' . $this->getCondition(),
                $this->model->getConditionVariables(),
                $this->model->getConditionVariableTypes()
            );
        } catch (Exception) {
            return 0;
        }
    }
}
