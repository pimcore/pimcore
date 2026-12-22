<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Model\DataObject\Fieldcollection\Data;

use Exception;
use Pimcore\Db\Helper;
use Pimcore\Model;
use Pimcore\Model\DataObject\ClassDefinition\Data\CustomResourcePersistingInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\ResourcePersistenceAwareInterface;

/**
 * @internal
 *
 * @property \Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData $model
 */
class Dao extends Model\Dao\AbstractDao
{
    /**
     *
     * @throws Exception
     */
    public function save(Model\DataObject\Concrete $object, array $params = [], bool|array $saveRelationalData = true): void
    {
        $tableName = $this->model->getDefinition()->getTableName($object->getClass());
        $data = [
            'id' => $object->getId(),
            'index' => $this->model->getIndex(),
            'fieldname' => $this->model->getFieldname(),
        ];
        $context = [
            'containerType' => 'fieldcollection',
            'containerKey' => $this->model->getType(),
            'fieldname' => $this->model->getFieldname(),
            'index' => $this->model->getIndex(),
        ];
        // all rows are rewritten on every save, so only the item knows whether it was stored
        $isUpdate = $this->model->isStored();

        foreach ($this->model->getDefinition()->getFieldDefinitions() as $fieldName => $fd) {
            $getter = 'get' . ucfirst($fieldName);

            if ($fd instanceof CustomResourcePersistingInterface) {
                if (!$fd instanceof Model\DataObject\ClassDefinition\Data\Localizedfields && $fd->supportsDirtyDetection() && !$saveRelationalData) {
                    continue;
                }

                // for fieldtypes which have their own save algorithm eg. relational data types, ...
                // no isUpdate here: it would select update over insert, but the rows were just deleted
                $params = array_merge($params, [
                    'saveRelationalData' => $saveRelationalData,
                    'context' => $context,
                ]);

                if ($fd instanceof Model\DataObject\ClassDefinition\Data\Relations\AbstractRelations
                            && ($params['saveRelationalData']['saveFieldcollectionRelations'] ?? false)) {
                    $params['forceSave'] = true;
                }

                $fd->save(
                    $this->model, $params
                );
            }
            if ($fd instanceof ResourcePersistenceAwareInterface) {
                $fieldDefinitionParams = [
                    'owner' => $this->model, //\Pimcore\Model\DataObject\Fieldcollection\Data\Dao
                    'fieldname' => $fd->getName(),
                    'isUpdate' => $isUpdate,
                    'context' => $context,
                ];
                if (is_array($fd->getColumnType())) {
                    $insertDataArray = $fd->getDataForResource($this->model->$getter(), $object, $fieldDefinitionParams);
                    $data = array_merge($data, $insertDataArray);
                    $this->model->set($fieldName, $fd->getDataFromResource($insertDataArray, $object, $fieldDefinitionParams));
                } else {
                    $insertData = $fd->getDataForResource($this->model->$getter(), $object, $fieldDefinitionParams);
                    $data[$fd->getName()] = $insertData;
                    $this->model->set($fieldName, $fd->getDataFromResource($insertData, $object, $fieldDefinitionParams));
                }

                $this->model->markFieldDirty($fieldName, false);
            }
        }

        $this->db->insert($tableName, Helper::quoteDataIdentifiers($this->db, $data));

        // the item already holds its defaults, so a retry after a rollback stores the same values
        $this->model->markStored();
    }
}
