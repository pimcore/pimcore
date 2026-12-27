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

namespace Pimcore\Model\DataObject\ClassDefinition\Data;

use Exception;
use Pimcore\Db;
use Pimcore\Logger;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;

class ReverseObjectRelation extends ManyToManyObjectRelation implements DerivedValueInterface, DataContainerAwareInterface
{
    /**
     * @internal
     */
    public ?string $ownerClassName = null;

    /**
     * @internal
     *
     */
    public ?string $ownerClassId = null;

    /**
     * @internal
     *
     */
    public string $ownerFieldName;

    public function isValueDerived(): bool
    {
        return true;
    }

    /**
     * ReverseObjectRelation must be lazy loading!
     *
     * @internal
     */
    public bool $lazyLoading = true;

    public function setClasses(array $classes): static
    {
        //dummy, classes are set from owner classId
        return $this;
    }

    /**
     * @return $this
     */
    public function setOwnerClassName(string $ownerClassName): static
    {
        $this->ownerClassName = $ownerClassName;

        return $this;
    }

    public function getOwnerClassName(): ?string
    {
        //fallback for legacy data
        if (empty($this->ownerClassName) && $this->ownerClassId) {
            try {
                if (empty($this->ownerClassId)) {
                    return null;
                }
                $class = DataObject\ClassDefinition::getById($this->ownerClassId);
                if ($class instanceof DataObject\ClassDefinition) {
                    $this->ownerClassName = $class->getName();
                }
            } catch (Exception $e) {
                Logger::error($e->getMessage());
            }
        }

        return $this->ownerClassName;
    }

    /**
     * @return $this
     */
    public function setOwnerClassId(string $ownerClassId): static
    {
        $this->ownerClassId = $ownerClassId;

        return $this;
    }

    public function getOwnerClassId(): ?string
    {
        try {
            $this->updateOwnerClassId();
        } catch (Exception $e) {
            Logger::error($e->getMessage());
        }

        if (empty($this->ownerClassId)) {
            Logger::error('Reverse relation '.$this->getName().' has no owner class assigned');

            return null;
        }

        return $this->ownerClassId;
    }

    public function preSave(mixed $containerDefinition, array $params = []): void
    {
        $this->updateOwnerClassId();
    }

    public function postSave(mixed $containerDefinition, array $params = []): void
    {
    }

    /**
     * The owner class is selected by its name, but its relation table is addressed by the class id. An
     * edited definition arrives without an id (new field) or with the id of the previous owner class
     * (changed field), and a deployed one with the id the class has in the other installation, so the
     * name decides. The id is kept if no class has that name, e.g. because the owner class was renamed
     * after this field was configured.
     */
    private function updateOwnerClassId(): void
    {
        if (empty($this->ownerClassName)) {
            return;
        }

        $ownerClass = $this->ownerClassId ? DataObject\ClassDefinition::getById($this->ownerClassId) : null;
        if ($ownerClass?->getName() === $this->ownerClassName) {
            return;
        }

        $ownerClass = DataObject\ClassDefinition::getByName($this->ownerClassName);
        if ($ownerClass instanceof DataObject\ClassDefinition) {
            $this->ownerClassId = $ownerClass->getId();
        }
    }

    public function getOwnerFieldName(): string
    {
        return $this->ownerFieldName;
    }

    public function setOwnerFieldName(string $fieldName): static
    {
        $this->ownerFieldName = $fieldName;

        return $this;
    }

    protected function allowObjectRelation(DataObject\AbstractObject $object): bool
    {
        //only relations of owner type are allowed
        $ownerClass = DataObject\ClassDefinition::getByName($this->getOwnerClassName());
        if ($ownerClass instanceof DataObject\ClassDefinition && $object instanceof DataObject\Concrete && $ownerClass->getId() == $object->getClassId()) {
            $fd = $ownerClass->getFieldDefinition($this->getOwnerFieldName());
            if ($fd instanceof DataObject\ClassDefinition\Data\Relations\AbstractRelations) {
                return true;
            }
        }

        return false;
    }

    public function checkValidity(mixed $data, bool $omitMandatoryCheck = false, array $params = []): void
    {
        //TODO
        if (!$omitMandatoryCheck && $this->getMandatory() && empty($data)) {
            throw (new StructuredValidationException('Empty mandatory field [ '.$this->getName().' ]'))
                ->setTranslation(ValidationMessageKey::MANDATORY);
        }

        if (is_array($data)) {
            foreach ($data as $o) {
                $allowClass = $this->allowObjectRelation($o);
                if (!$allowClass || !($o instanceof DataObject\Concrete)) {
                    throw (new StructuredValidationException(
                        'Invalid non owner object relation to object ['.$o->getId().']'
                    ))
                        ->setTranslation(ValidationMessageKey::INVALID_RELATION);
                }
            }
        }
    }

    public function load(Localizedfield|AbstractData|\Pimcore\Model\DataObject\Objectbrick\Data\AbstractData|Concrete $object, array $params = []): array
    {
        if ($this->getOwnerClassId() === null) {
            return [];
        }

        $data = $this->loadData($this->loadRelationRows($object, $params), $object, $params);
        $object->markFieldDirty($this->getName(), false);

        return $data['data'];
    }

    /**
     * @internal
     */
    protected function loadRelationRows(Localizedfield|AbstractData|\Pimcore\Model\DataObject\Objectbrick\Data\AbstractData|Concrete $object, array $params = []): array
    {
        $ownerClassId = $this->getOwnerClassId();
        if ($ownerClassId === null) {
            return [];
        }

        $db = Db::get();
        // the referencing relations are returned in the order in which they were stored
        $relations = $db->fetchAllAssociative('SELECT * FROM object_relations_'.$ownerClassId." WHERE dest_id = ? AND fieldname = ? AND ownertype = 'object' ORDER BY id", [$object->getId(), $this->getOwnerFieldName()]);

        return array_map(static function ($relation) {
            $relation['dest_id'] = $relation['src_id'];
            unset($relation['src_id']);

            return $relation;
        }, $relations);
    }

    public function getCacheTags(mixed $data, array $tags = []): array
    {
        return $tags;
    }

    public function resolveDependencies(mixed $data): array
    {
        return [];
    }

    public function preGetData(mixed $container, array $params = []): array
    {
        $data = $this->load($container);

        return $this->filterUnpublishedElements($data);
    }

    /**
     * @return false
     */
    public function supportsInheritance(): bool
    {
        return false;
    }

    public function getFieldType(): string
    {
        return 'reverseObjectRelation';
    }

    public function getClasses(): array
    {
        if ($this->ownerClassName) {
            return Model\Element\Service::fixAllowedTypes([$this->ownerClassName], 'classes');
        }

        return [];
    }

    public function getFilterConditionExt(mixed $value, string $operator, array $params = []): string
    {
        $noResult = '1 = 0';

        $tablePrefix = $params['tablePrefix'] ?? null;

        if (null === $tablePrefix) {
            throw new Exception('Function ReverseObjectRelation::getFilterConditionExt called without a table prefix.');
        }

        $ownerClassId = $this->getOwnerClassId();
        if ($ownerClassId === null) {
            // no owner class resolved (getOwnerClassId() logs why), so there is no relation table
            // to query - the same situation load() answers with an empty result
            return $noResult;
        }

        $db = \Pimcore\Db::get();

        if ($value === null || $value === 'null') {
            // An empty filter value means "no relation from the owner side": select the objects
            // that are not referenced by any object of the owner class through the owner field.
            //
            // The destination type is constrained as well: object_relations_* also holds asset and
            // document destinations, whose ids share a sequence with nothing - an asset dest_id can
            // equal an object id - so a mixed relation would otherwise mark an unrelated object as
            // referenced and drop it from the result.
            return $tablePrefix . 'id NOT IN ('
                . 'SELECT dest_id FROM object_relations_' . $ownerClassId
                . ' WHERE fieldname = ' . $db->quote($this->getOwnerFieldName())
                . " AND ownertype = 'object' AND type = 'object'"
            . ')';
        }

        if ($operator === '=') {
            $subFilter = '`' . 'src_id' . '`' . ' = ' . $db->quote((string) $value);
        } elseif ($operator === 'LIKE' || $operator === 'IN') {
            $values = explode(',', $value);
            // we treat LIKE and IN the same. UI sends LIKE
            $fieldConditions = array_map(function ($value) use ($db) {
                return '`' . 'src_id' . '`' . ' = ' . $db->quote((string) $value);
            }, array_filter($values));
            if (!empty($fieldConditions)) {
                // we use OR
                $subFilter = '(' . implode(' OR ', $fieldConditions) . ')';
            } else {
                return $noResult;
            }
        } else {
            return $noResult;
        }

        // we are looking for membership in the reverse relation
        return $tablePrefix . 'id IN ('
            . 'SELECT dest_id FROM object_relations_'. $ownerClassId
            . ' WHERE '. $subFilter
            . ' AND fieldname = ' . $db->quote($this->getOwnerFieldName())
            . " AND ownertype = 'object' AND type = 'object'"
        . ')';
    }
}
