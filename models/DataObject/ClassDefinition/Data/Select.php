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

use InvalidArgumentException;
use JsonSerializable;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Service;
use Pimcore\Model\DataObject\Classificationstore\KeyFilter;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Normalizer\NormalizerInterface;

class Select extends Data implements
    ResourcePersistenceAwareInterface,
    QueryResourcePersistenceAwareInterface,
    TypeDeclarationSupportInterface,
    EqualComparisonInterface,
    VarExporterInterface,
    JsonSerializable,
    NormalizerInterface,
    LayoutDefinitionEnrichmentInterface,
    FieldDefinitionEnrichmentInterface,
    OptionsProviderInterface
{
    use Model\DataObject\Traits\SimpleComparisonTrait;
    use DataObject\Traits\SimpleNormalizerTrait;
    use DataObject\Traits\DefaultValueTrait;
    use DataObject\ClassDefinition\DynamicOptionsProvider\SelectionProviderTrait;
    use DataObject\Traits\DataWidthTrait;
    use OptionsProviderTrait;

    /**
     * Available options to select
     *
     * @internal
     *
     */
    public protected(set) ?array $options = null;

    /**
     * @internal
     *
     */
    public protected(set) ?string $defaultValue = null;

    /**
     * Column length
     *
     * @internal
     *
     */
    public protected(set) int $columnLength = 190;

    /**
     * @internal
     */
    public protected(set) bool $dynamicOptions = false;

    /**
     * @internal
     */
    public protected(set) bool $enforceValidation = false;

    public function getColumnLength(): int
    {
        return $this->columnLength;
    }

    public function setColumnLength(int $columnLength): static
    {
        if ($columnLength) {
            $this->columnLength = $columnLength;
        }

        return $this;
    }

    public function getColumnType(): string
    {
        return 'varchar(' . $this->getColumnLength() . ')';
    }

    public function getQueryColumnType(): string
    {
        return $this->getColumnType();
    }

    public function getOptions(): ?array
    {
        return $this->options;
    }

    public function setOptions(?array $options): static
    {
        if (is_array($options)) {
            $this->options = [];
            foreach ($options as $option) {
                $option = (array)$option;
                if (!array_key_exists('key', $option) || !array_key_exists('value', $option)) {
                    throw new InvalidArgumentException('Please provide select options as associative array with fields "key" and "value"');
                }

                $this->options[] = $option;
            }
        } else {
            $this->options = null;
        }

        return $this;
    }

    /**
     *
     *
     * @see ResourcePersistenceAwareInterface::getDataForResource
     */
    public function getDataForResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): null|string|int
    {
        $data = $this->handleDefaultValue($data, $object, $params);

        return $data;
    }

    /**
     * @param null|DataObject\Concrete $object
     *
     * @see ResourcePersistenceAwareInterface::getDataFromResource
     */
    public function getDataFromResource(mixed $data, ?Concrete $object = null, array $params = []): null|string|int
    {
        return $data;
    }

    /**
     *
     *
     * @see QueryResourcePersistenceAwareInterface::getDataForQueryResource
     */
    public function getDataForQueryResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        return $this->getDataForResource($data, $object, $params);
    }

    /**
     *
     *
     * @see Data::getDataForEditmode
     *
     */
    public function getDataForEditmode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): null|string|int
    {
        return $this->getDataForResource($data, $object, $params);
    }

    /**
     *
     *
     * @see Data::getDataFromEditmode
     *
     */
    public function getDataFromEditmode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): null|string|int
    {
        return $this->getDataFromResource($data, $object, $params);
    }

    /**
     *
     *
     * @see Data::getVersionPreview
     *
     */
    public function getVersionPreview(mixed $data, ?DataObject\Concrete $object = null, array $params = []): string
    {
        return htmlspecialchars((string) $data, ENT_QUOTES, 'UTF-8');
    }

    public function isDiffChangeAllowed(Concrete $object, array $params = []): bool
    {
        return true;
    }

    /** See parent class.
     *
     */
    public function getDiffDataForEditMode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?array
    {
        $result = [];

        $diffdata = [];
        $diffdata['data'] = $data;
        $diffdata['disabled'] = false;
        $diffdata['field'] = $this->getName();
        $diffdata['key'] = $this->getName();
        $diffdata['type'] = $this->getFieldType();

        $value = '';
        foreach ($this->options as $option) {
            if ($option['value'] == $data) {
                $value = $option['key'];

                break;
            }
        }

        $diffdata['value'] = $value;
        $diffdata['title'] = !empty($this->title) ? $this->title : $this->name;

        $result[] = $diffdata;

        return $result;
    }

    public function checkValidity(mixed $data, bool $omitMandatoryCheck = false, array $params = []): void
    {
        if (!$omitMandatoryCheck && $this->getMandatory() && $this->isEmpty($data)) {
            throw (new StructuredValidationException('Empty mandatory field [ ' . $this->getName() . ' ]'))
                ->setTranslation(ValidationMessageKey::MANDATORY);
        }

        if (!$this->isEmpty($data) && $this->isEnforceValidation()) {
            // Ensure options providers are resolved
            if ($this->getOptions() === null) {
                $this->enrichFieldDefinition($params['context'] ?? []);
            }

            if (!$this->getOptions()) {
                return;
            }

            if (!$this->isValidOption($data)) {
                throw (new StructuredValidationException(
                    sprintf("Invalid option '%s' for field [ %s ]", $data, $this->getName())
                ))
                    ->setTranslation(ValidationMessageKey::INVALID_OPTION, ['value' => $data]);
            }
        }
    }

    /**
     * Validates if the provided data matches any of the available options.
     *
     */
    private function isValidOption(mixed $data): bool
    {
        $matches = array_filter(
            $this->getOptions(),
            function (array $option) use ($data) {
                if (!array_key_exists('value', $option)) {
                    return false;
                }

                return $option['value'] == $data;
            }
        );

        return count($matches) > 0;
    }

    public function isEmpty(mixed $data): bool
    {
        if (is_array($data)) {
            return count($data) < 1;
        }

        return (string) $data === '';
    }

    /**
     * @param DataObject\ClassDefinition\Data\Select $mainDefinition
     */
    public function synchronizeWithMainDefinition(DataObject\ClassDefinition\Data $mainDefinition): void
    {
        $this->options = $mainDefinition->options;
        $this->columnLength = $mainDefinition->columnLength;
        $this->defaultValue = $mainDefinition->defaultValue;
        $this->optionsProviderType = $mainDefinition->optionsProviderType;
        $this->optionsProviderClass = $mainDefinition->optionsProviderClass;
        $this->optionsProviderData = $mainDefinition->optionsProviderData;
    }

    public function isEnforceValidation(): bool
    {
        return $this->enforceValidation;
    }

    public function setEnforceValidation(bool $enforceValidation): void
    {
        $this->enforceValidation = $enforceValidation;
    }

    public function getDefaultValue(): ?string
    {
        return $this->defaultValue;
    }

    public function setDefaultValue(?string $defaultValue): void
    {
        // An empty default means "no default". Keeping '' would make a new object start with an
        // empty string instead of null, which e.g. a single-state workflow marking store reads as
        // an (invalid) place instead of falling back to its initial place.
        $this->defaultValue = $defaultValue === '' ? null : $defaultValue;
    }

    public function enrichFieldDefinition(array $context = []): static
    {
        $this->doEnrichDefinitionDefinition(null, $this->getName(),
            'fielddefinition', DataObject\ClassDefinition\Helper\OptionsProviderResolver::MODE_SELECT, $context);

        return $this;
    }

    public function enrichLayoutDefinition(?Concrete $object, array $context = []): static
    {
        $this->doEnrichDefinitionDefinition($object, $this->getName(),
            'layout', DataObject\ClassDefinition\Helper\OptionsProviderResolver::MODE_SELECT, $context);

        return $this;
    }

    /**
     * @param DataObject\Concrete|null $object
     *
     */
    public function getDataForGrid(mixed $data, ?Concrete $object = null, array $params = []): array|string|int|null
    {
        $optionsProvider = DataObject\ClassDefinition\Helper\OptionsProviderResolver::resolveProvider(
            $this->getOptionsProviderClass(),
            DataObject\ClassDefinition\Helper\OptionsProviderResolver::MODE_SELECT
        );

        if (!$this->useConfiguredOptions() && $optionsProvider !== null) {
            $context = $params['context'] ?? [];
            $context['object'] = $object;
            if ($object) {
                $context['class'] = $object->getClass();
            }

            $context['fieldname'] = $this->getName();
            $options = $optionsProvider->getOptions($context, $this);
            $this->setOptions($options);

            if (isset($params['purpose']) && $params['purpose'] == 'editmode') {
                $result = $data;
            } else {
                $result = ['value' => $data ?? null, 'options' => $this->getOptions()];
            }

            return $result;
        }

        return $data;
    }

    /**
     * returns sql query statement to filter according to this data types value(s)
     *
     * @param array $params optional params used to change the behavior
     *
     */
    public function getFilterConditionExt(mixed $value, string $operator, array $params = []): string
    {
        $value = is_array($value) ? current($value) : $value;
        $name = $params['name'] ?: $this->name;

        $db = \Pimcore\Db::get();
        $key = $db->quoteIdentifier($name);
        if (!empty($params['brickPrefix'])) {
            $key = $params['brickPrefix'].$key;
        }

        if ($operator === '=') {
            $quotedValue = $db->quote((string) $value);

            if ((string) $value === '') {
                return '(' . $key . ' IS NULL OR ' . $key . ' = ' . $quotedValue . ')';
            }

            return $key . ' = ' . $quotedValue . ' ';
        }
        if ($operator === 'LIKE') {
            $quotedValue = $db->quote('%' . $value . '%');

            return $key . ' LIKE ' . $quotedValue . ' ';
        }

        return '';
    }

    public function isFilterable(): bool
    {
        return true;
    }

    protected function doGetDefaultValue(Concrete $object, array $context = []): ?string
    {
        /** @var DataObject\ClassDefinition\DynamicOptionsProvider\SelectOptionsProviderInterface|null $optionsProvider */
        $optionsProvider = DataObject\ClassDefinition\Helper\OptionsProviderResolver::resolveProvider(
            $this->getOptionsProviderClass(),
            DataObject\ClassDefinition\Helper\OptionsProviderResolver::MODE_SELECT
        );
        if (!$this->useConfiguredOptions() && $optionsProvider !== null) {
            $context['object'] = $object;
            $context['class'] = $object->getClass();

            $context['fieldname'] = $this->getName();
            if (!isset($context['purpose'])) {
                $context['purpose'] = 'layout';
            }

            $defaultValue = $optionsProvider->getDefaultValue($context, $this);

            // same as the configured default: an empty string means "no default"
            return $defaultValue === '' ? null : $defaultValue;
        }

        return $this->getDefaultValue();
    }

    public function hasApplicableDefaultValue(Concrete $object, array $context = []): bool
    {
        // the default is resolved at runtime (options provider), the configured default value alone does not tell
        return parent::hasApplicableDefaultValue($object, $context)
            || !$this->isEmpty($this->doGetDefaultValue($object, $context));
    }

    public function jsonSerialize(): mixed
    {
        if (!$this->useConfiguredOptions() && $this->getOptionsProviderClass() && Service::doRemoveDynamicOptions()) {
            $this->options = null;
        }

        $data = parent::jsonSerialize();

        // Consumers of this API (e.g. the Studio class editor) expect "options" to always be an
        // array. Internally, null still means "not configured / not yet resolved" (see getOptions(),
        // checkValidity()), so only the serialized representation is normalized here.
        $data['options'] ??= [];

        return $data;
    }

    public function resolveBlockedVars(): array
    {
        $blockedVars = parent::resolveBlockedVars();

        if (!$this->useConfiguredOptions() && $this->getOptionsProviderClass()) {
            $blockedVars[] = 'options';
        }

        return $blockedVars;
    }

    public function getParameterTypeDeclaration(): ?string
    {
        return '?string';
    }

    public function getReturnTypeDeclaration(): ?string
    {
        return '?string';
    }

    public function getPhpdocInputType(): ?string
    {
        return 'string|null';
    }

    public function getPhpdocReturnType(): ?string
    {
        return 'string|null';
    }

    public function isEqual(mixed $oldValue, mixed $newValue): bool
    {
        return $oldValue == $newValue;
    }

    public function getFieldType(): string
    {
        return 'select';
    }

    public function getClassificationStoreKeyFilter(): KeyFilter
    {
        return KeyFilter::Term;
    }
}
