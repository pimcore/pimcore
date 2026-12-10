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
use Pimcore\Logger;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data\QuantityValue\FilterValueFormatter;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Model\Exception\NotFoundException;

class QuantityValue extends AbstractQuantityValue
{
    const DECIMAL_SIZE_DEFAULT = 64;

    const DECIMAL_PRECISION_DEFAULT = 0;

    /**
     * @internal
     */
    public protected(set) float|int|string|null $defaultValue = null;

    /**
     * @internal
     */
    public protected(set) bool $integer = false;

    /**
     * @internal
     */
    public protected(set) bool $unsigned = false;

    /**
     * @internal
     */
    public protected(set) ?float $minValue = null;

    /**
     * @internal
     */
    public protected(set) ?float $maxValue = null;

    /**
     * This is the x part in DECIMAL(x, y) and denotes the total amount of digits. In MySQL this is called precision
     * but as decimalPrecision already existed to denote the amount of digits after the point (as it is called on the ExtJS
     * number field), decimalSize was chosen instead.
     *
     * @internal
     */
    public protected(set) ?int $decimalSize = null;

    /**
     * This is the y part in DECIMAL(x, y) and denotes amount of digits after a comma. In MySQL this is called scale. See
     * comment on decimalSize.
     *
     * @internal
     */
    public protected(set) ?int $decimalPrecision = null;

    public function getDefaultValue(): float|int|string|null
    {
        if ($this->defaultValue !== null) {
            return $this->toNumeric($this->defaultValue);
        }

        return null;
    }

    public function setDefaultValue(float|int|string|null $defaultValue): void
    {
        if ((string)$defaultValue !== '') {
            $this->defaultValue = $defaultValue;
        } else {
            $this->defaultValue = null;
        }
    }

    public function setInteger(bool $integer): void
    {
        $this->integer = $integer;
    }

    public function getInteger(): bool
    {
        return $this->integer;
    }

    public function setMaxValue(?float $maxValue): void
    {
        $this->maxValue = $maxValue;
    }

    public function getMaxValue(): ?float
    {
        return $this->maxValue;
    }

    public function setMinValue(?float $minValue): void
    {
        $this->minValue = $minValue;
    }

    public function getMinValue(): ?float
    {
        return $this->minValue;
    }

    public function setUnsigned(bool $unsigned): void
    {
        $this->unsigned = $unsigned;
    }

    public function getUnsigned(): bool
    {
        return $this->unsigned;
    }

    public function getDecimalSize(): ?int
    {
        return $this->decimalSize;
    }

    public function setDecimalSize(?int $decimalSize): void
    {
        if (!is_numeric($decimalSize)) {
            $decimalSize = null;
        }

        $this->decimalSize = $decimalSize;
    }

    public function setDecimalPrecision(?int $decimalPrecision): void
    {
        if (!is_numeric($decimalPrecision)) {
            $decimalPrecision = null;
        }

        $this->decimalPrecision = $decimalPrecision;
    }

    public function getDecimalPrecision(): ?int
    {
        return $this->decimalPrecision;
    }

    public function getColumnType(): array
    {
        if ($this->getInteger()) {
            return [
                'value' => 'bigint(20)',
                'unit' => 'varchar(50)',
            ];
        }

        if ($this->isDecimalType()) {
            return [
                'value' => $this->buildDecimalColumnType(),
                'unit' => 'varchar(50)',
            ];
        }

        return [
            'value' => 'double',
            'unit' => 'varchar(50)',
        ];
    }

    public function getQueryColumnType(): array
    {
        return $this->getColumnType();
    }

    private function isDecimalType(): bool
    {
        return null !== $this->getDecimalSize() || null !== $this->getDecimalPrecision();
    }

    private function buildDecimalColumnType(): string
    {
        // decimalPrecision already existed in earlier versions to denote the amount of digits after the
        // comma (and is used in ExtJS). To avoid migrations, decimalSize was chosen to denote the total amount
        // of supported digits despite the confusing naming.
        //
        // The two properties used in the class definition translate to the following MySQL naming:
        //
        // DECIMAL(precision, scale) = DECIMAL(decimalSize, decimalPrecision)

        // these are named after what MySQL expects - DECIMAL(precision, scale)
        $precision = self::DECIMAL_SIZE_DEFAULT;
        $scale = self::DECIMAL_PRECISION_DEFAULT;

        if (null !== $this->decimalSize) {
            $precision = (int)$this->decimalSize;
        }

        if (null !== $this->decimalPrecision) {
            $scale = (int)$this->decimalPrecision;
        }

        if ($precision < 1 || $precision > 65) {
            throw new InvalidArgumentException('Decimal precision must be a value between 1 and 65');
        }

        if ($scale < 0 || $scale > 30 || $scale > $precision) {
            throw new InvalidArgumentException('Decimal scale must be a value between 0 and 30');
        }

        if ($scale > $precision) {
            throw new InvalidArgumentException(sprintf(
                'Decimal scale can\'t be larger than precision (%d)',
                $precision
            ));
        }

        return sprintf('DECIMAL(%d, %d)', $precision, $scale);
    }

    public function getDataFromResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?Model\DataObject\Data\QuantityValue
    {
        $dataValue = $data[$this->getName() . '__value'];
        $dataUnit =  $data[$this->getName() . '__unit'];

        if ($dataValue !== null || $dataUnit) {
            if ($dataValue !== null && !is_numeric($dataValue)) {
                $value = $this->toNumeric($dataValue);
            } else {
                $value = $dataValue;
            }

            try {
                $quantityValue = new Model\DataObject\Data\QuantityValue($value === null ? null : (float)$value, $dataUnit);

                if (isset($params['owner'])) {
                    $quantityValue->_setOwner($params['owner']);
                    $quantityValue->_setOwnerFieldname($params['fieldname']);
                    $quantityValue->_setOwnerLanguage($params['language'] ?? null);
                }

                return $quantityValue;
            } catch (NotFoundException $e) {
                Logger::warning('QuantityValue could not loaded from resource: ' . $e);
            }
        }

        return null;
    }

    public function getDataFromGridEditor(array $data, ?Concrete $object = null, array $params = []): ?Model\DataObject\Data\QuantityValue
    {
        return $this->getDataFromEditmode($data, $object, $params);
    }

    public function getDataFromEditmode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?Model\DataObject\Data\QuantityValue
    {
        if (strlen((string)$data['value']) > 0 || $data['unit']) {
            if (empty($data['unit']) || $data['unit'] == -1) {
                return new Model\DataObject\Data\QuantityValue($data['value'], null);
            }

            return new Model\DataObject\Data\QuantityValue($data['value'], $data['unit']);
        }

        return null;
    }

    public function checkValidity(mixed $data, bool $omitMandatoryCheck = false, array $params = []): void
    {
        if (
            !$omitMandatoryCheck
            && $this->getMandatory()
            && ($data === null || $data->getValue() === null || $data->getUnitId() === null)
        ) {
            throw (new StructuredValidationException('Empty mandatory field [ '.$this->getName().' ]'))
                ->setTranslation(ValidationMessageKey::MANDATORY);
        }

        if ($data !== null && !$this->isEmpty($data->getValue()) && !is_numeric($data->getValue())) {
            throw (new StructuredValidationException(
                'field ['.$this->getName().' ] - invalid numeric data [' . $data->getValue() . '] '
            ))
                ->setTranslation(ValidationMessageKey::NOT_NUMERIC, ['value' => $data->getValue()]);
        }

        if (!empty($data) && !$omitMandatoryCheck) {
            $value = $data->getValue();
            if ((!empty($value) && !is_numeric($data->getValue()))) {
                throw new Model\Element\ValidationException('Invalid dimension unit data ' . $this->getName());
            }
        }

        if ($data !== null && !$this->isEmpty($data->getValue())) {
            $value = $this->toNumeric($data->getValue());

            if ($value >= PHP_INT_MAX) {
                throw new Model\Element\ValidationException('Value exceeds PHP_INT_MAX please use an input data type instead of numeric!');
            }

            if ($this->getInteger() && str_contains((string)$value, '.')) {
                throw (new StructuredValidationException('Value in field [ '.$this->getName().' ] is not an integer'))
                    ->setTranslation(ValidationMessageKey::NOT_INTEGER, ['value' => $data->getValue()]);
            }

            if ($this->getMinValue() !== null && $this->getMinValue() > $value) {
                throw (new StructuredValidationException(
                    'Value in field [ '.$this->getName().' ] is not at least ' . $this->getMinValue()
                ))
                    ->setTranslation(
                        ValidationMessageKey::MIN_VALUE,
                        [
                            'min' => $this->getMinValue(),
                            'value' => $data->getValue(),
                        ],
                    );
            }

            if ($this->getMaxValue() !== null && $value > $this->getMaxValue()) {
                throw (new StructuredValidationException(
                    'Value in field [ '.$this->getName().' ] is bigger than ' . $this->getMaxValue()
                ))
                    ->setTranslation(
                        ValidationMessageKey::MAX_VALUE,
                        [
                            'max' => $this->getMaxValue(),
                            'value' => $data->getValue(),
                        ],
                    );
            }

            if ($this->getUnsigned() && $value < 0) {
                throw (new StructuredValidationException(
                    'Value in field [ '.$this->getName().' ] is not unsigned (bigger than 0)'
                ))
                    ->setTranslation(ValidationMessageKey::NOT_UNSIGNED, ['value' => $data->getValue()]);
            }
        }
    }

    private function toNumeric(mixed $value): float|int|string
    {
        $value = str_replace(',', '.', (string) $value);

        if ($this->isDecimalType()) {
            return $value;
        }

        if (!str_contains($value, '.')) {
            return (int) $value;
        }

        return (float) $value;
    }

    protected function doGetDefaultValue(Concrete $object, array $context = []): ?Model\DataObject\Data\QuantityValue
    {
        if ($this->getDefaultValue() || $this->getDefaultUnit()) {
            return new Model\DataObject\Data\QuantityValue($this->getDefaultValue(), $this->getDefaultUnit());
        }

        return null;
    }

    public function isEqual(mixed $oldValue, mixed $newValue): bool
    {
        if ($oldValue === null && $newValue === null) {
            return true;
        }

        if (!$oldValue instanceof Model\DataObject\Data\AbstractQuantityValue) {
            return false;
        }

        if (!$newValue instanceof Model\DataObject\Data\AbstractQuantityValue) {
            return false;
        }

        return $this->toNumeric($oldValue->getValue()) === $this->toNumeric($newValue->getValue())
            && $this->prepareUnitIdForComparison($oldValue->getUnitId()) === $this->prepareUnitIdForComparison($newValue->getUnitId());
    }

    public function getParameterTypeDeclaration(): ?string
    {
        return '?\\' . Model\DataObject\Data\QuantityValue::class;
    }

    public function getReturnTypeDeclaration(): ?string
    {
        return '?\\' . Model\DataObject\Data\QuantityValue::class;
    }

    public function getPhpdocInputType(): ?string
    {
        return '\\' . Model\DataObject\Data\QuantityValue::class . '|null';
    }

    public function getPhpdocReturnType(): ?string
    {
        return '\\' . Model\DataObject\Data\QuantityValue::class . '|null';
    }

    public function denormalize(mixed $value, array $params = []): ?Model\DataObject\Data\QuantityValue
    {
        if (is_array($value)) {
            return new Model\DataObject\Data\QuantityValue($value['value'], $value['unitId']);
        }

        return null;
    }

    public function getFieldType(): string
    {
        return 'quantityValue';
    }

    public function getFilterConditionExt(mixed $value, string $operator, array $params = []): string
    {
        $db = \Pimcore\Db::get();
        $name = $params['name'] ?: $this->name;
        $key = $db->quoteIdentifier($name);

        if (!empty($params['brickPrefix'])) {
            $key = $params['brickPrefix'].$key;
        }

        $isClassificationStoreKey = str_starts_with($name, 'cskey_');

        if ($operator === 'in') {
            $rawValue = $isClassificationStoreKey ? ($value[0][0] ?? null) : $value;
            $values = array_filter(explode(',', (string) $rawValue), static fn (string $v): bool => $v !== '');

            foreach ($values as $v) {
                if (!is_numeric($v)) {
                    return '1 = 0';
                }
            }

            if (empty($values)) {
                return '1 = 0';
            }

            $quotedValues = implode(',', array_map(static fn (string $v): string => $db->quote($v), $values));

            if ($isClassificationStoreKey) {
                return $key . '.' . $db->quoteIdentifier('value') . ' IN (' . $quotedValues . ') ';
            }

            return $key . ' IN (' . $quotedValues . ') ';
        }

        if ($isClassificationStoreKey) {
            if (!is_numeric($value[0][0]) || !in_array($operator, self::$validFilterOperators)) {
                return '1 = 0';
            }

            return $key .'.'. $db->quoteIdentifier('value') . ' ' . $operator . ' ' . FilterValueFormatter::format($db, (string) $value[0][0]) . ' ';
        }

        return $key . ' ' . $operator . ' ' . (is_string($value) ? $db->quote($value) : $value) . ' ';
    }
}
