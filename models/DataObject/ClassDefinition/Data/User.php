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
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Service;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;

class User extends Model\DataObject\ClassDefinition\Data\Select
{
    /**
     * @internal
     */
    public bool $unique = false;

    /**
     * @see ResourcePersistenceAwareInterface::getDataFromResource
     *
     * @param null|Model\DataObject\Concrete $object
     *
     */
    public function getDataFromResource(mixed $data, ?Concrete $object = null, array $params = []): ?string
    {
        if (!empty($data)) {
            try {
                $this->checkValidity($data, true, $params);
            } catch (Exception $e) {
                $data = null;
            }
        }

        return $data ? (string) $data : null;
    }

    /**
     * @see ResourcePersistenceAwareInterface::getDataForResource
     *
     * @param Model\DataObject\Concrete|null $object
     *
     */
    public function getDataForResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        if (!empty($data)) {
            try {
                $this->checkValidity($data, true, $params);
            } catch (Exception $e) {
                $data = null;
            }
        }

        return $data;
    }

    /**
     * @internal
     */
    public function configureOptions(): void
    {
        $list = new Model\User\Listing();
        $list->setOrder('asc');
        $list->setOrderKey('name');

        $options = [];
        foreach ($list->getDao()->loadOptionRows() as $row) {
            $value = $row['name'];
            $first = $row['firstname'];
            $last = $row['lastname'];
            if (!empty($first) || !empty($last)) {
                $value .= ' (' . $first . ' ' . $last . ')';
            }
            $options[] = [
                'value' => (int) $row['id'],
                'key' => $value,
            ];
        }
        $this->setOptions($options);
    }

    public function checkValidity(mixed $data, bool $omitMandatoryCheck = false, array $params = []): void
    {
        if (!$omitMandatoryCheck && $this->getMandatory() && empty($data)) {
            throw (new StructuredValidationException('Empty mandatory field [ '.$this->getName().' ]'))
                ->setTranslation(ValidationMessageKey::MANDATORY);
        }

        if (!empty($data)) {
            $user = Model\User::getById((int)$data);
            if (!$user instanceof Model\User) {
                throw (new StructuredValidationException('Invalid user reference'))
                    ->setTranslation(ValidationMessageKey::INVALID_RELATION);
            }
        }
    }

    public function getDataForSearchIndex(DataObject\Localizedfield|DataObject\Fieldcollection\Data\AbstractData|DataObject\Objectbrick\Data\AbstractData|DataObject\Concrete $object, array $params = []): string
    {
        return '';
    }

    public static function __set_state(array $data): static
    {
        return parent::__set_state($data);
    }

    public function __sleep(): array
    {
        $vars = get_object_vars($this);
        unset($vars['options']);

        return array_keys($vars);
    }

    public function enrichFieldDefinition(array $context = []): static
    {
        parent::enrichFieldDefinition($context);
        $this->configureOptionsIfUnresolved();

        return $this;
    }

    public function enrichLayoutDefinition(?Concrete $object, array $context = []): static
    {
        parent::enrichLayoutDefinition($object, $context);
        $this->configureOptionsIfUnresolved();

        return $this;
    }

    /**
     * Enrichment is not a load hook: FieldDefinitionEnrichmentModelTrait::getFieldDefinitions() and
     * getFieldDefinition() enrich definitions that the runtime cache already holds, and Concrete\Dao::getData()
     * calls getFieldDefinitions() for every object it loads, so in the admin context a definition is enriched
     * once per read rather than once per load. The list this definition has already resolved is therefore
     * reused for the rest of the request, which is as long as it can be trusted anyway: a definition loaded
     * from the class cache starts with null options, because __sleep() and resolveBlockedVars() keep them out
     * of the serialized definition. Both enrichment methods share the result - they are reached in either
     * order and resolve the same list, which has no object and no layout in it.
     */
    private function configureOptionsIfUnresolved(): void
    {
        if ($this->getOptions() === null) {
            $this->configureOptions();
        }
    }

    public function jsonSerialize(): mixed
    {
        if (Service::doRemoveDynamicOptions()) {
            $this->options = null;
        }

        return parent::jsonSerialize();
    }

    public function resolveBlockedVars(): array
    {
        $blockedVars = parent::resolveBlockedVars();
        $blockedVars[] = 'options';

        return $blockedVars;
    }

    public function getUnique(): bool
    {
        return $this->unique;
    }

    public function setUnique(bool $unique): void
    {
        $this->unique = $unique;
    }

    public function getFieldType(): string
    {
        return 'user';
    }
}
