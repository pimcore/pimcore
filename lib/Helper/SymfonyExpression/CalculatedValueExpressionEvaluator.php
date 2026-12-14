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

namespace Pimcore\Helper\SymfonyExpression;

use Pimcore\Model\DataObject\ClassDefinition\Data\CalculatedValue as CalculatedValueDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\CalculatedValue;
use Pimcore\Normalizer\NormalizerInterface;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;
use Symfony\Component\ExpressionLanguage\Node\GetAttrNode;
use Symfony\Component\ExpressionLanguage\Node\NameNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\Node\NullCoalescedNameNode;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * Evaluates the expression of a calculated value (calculator type "expression") on plain arrays.
 *
 * An expression never gets a live data object. `object` is an array that only holds the fields the
 * expression reads (`object['price']`), each one the normalized value of the field (the same format
 * the field's `NormalizerInterface` produces) plus a fixed set of system fields. `data` is an array
 * with the context of the calculated value. ExpressionLanguage cannot call a method on an array, so
 * no model, DAO, static method or getter with side effects is reachable from an expression.
 *
 * The expression is analyzed once, before anything is loaded: method calls, property access and
 * dynamic keys (`object[data['fieldname']]`) are rejected with a SyntaxError, and the field keys it
 * reads are collected. Only those fields are read and normalized.
 *
 * @internal
 */
final class CalculatedValueExpressionEvaluator
{
    public const VARIABLE_OBJECT = 'object';

    public const VARIABLE_DATA = 'data';

    /**
     * System fields every expression can read, with the getter that provides them. They win over a
     * class field of the same name.
     */
    private const SYSTEM_FIELDS = [
        'id' => 'getId',
        'key' => 'getKey',
        'fullPath' => 'getFullPath',
        'parentId' => 'getParentId',
        'published' => 'getPublished',
        'creationDate' => 'getCreationDate',
        'modificationDate' => 'getModificationDate',
        'className' => 'getClassName',
    ];

    /**
     * @var array<string, list<string>> the field keys read from `object`, by expression
     */
    private array $referencedFields = [];

    public function __construct(private readonly ExpressionLanguage $expressionLanguage)
    {
    }

    /**
     * @throws SyntaxError if the expression is not allowed or reads a field that is not available
     */
    public function evaluate(string $expression, Concrete $object, ?CalculatedValue $data = null): mixed
    {
        $fields = $this->getReferencedFields($expression);

        return $this->expressionLanguage->evaluate($expression, [
            self::VARIABLE_OBJECT => $this->buildObject($object, $fields),
            self::VARIABLE_DATA => $this->buildData($data),
        ]);
    }

    /**
     * Parses the expression (once, the result is cached) and returns the keys it reads from `object`.
     *
     * @return list<string>
     *
     * @throws SyntaxError
     */
    public function getReferencedFields(string $expression): array
    {
        if (isset($this->referencedFields[$expression])) {
            return $this->referencedFields[$expression];
        }

        $parsed = $this->expressionLanguage->parse($expression, [self::VARIABLE_OBJECT, self::VARIABLE_DATA]);

        $fields = [];
        $this->collectFields($parsed->getNodes(), $fields);

        return $this->referencedFields[$expression] = array_keys($fields);
    }

    /**
     * @param array<string, true> $fields
     *
     * @throws SyntaxError
     */
    private function collectFields(Node $node, array &$fields): void
    {
        if ($node instanceof GetAttrNode) {
            if ($node->attributes['type'] !== GetAttrNode::ARRAY_CALL) {
                throw new SyntaxError(
                    'Method calls and property access are not available in expressions, read values with array access, e.g. object["price"]'
                );
            }

            $base = $node->nodes['node'];
            if ($this->isObjectVariable($base)) {
                $key = $node->nodes['attribute'];
                if (!$key instanceof ConstantNode || !is_string($key->attributes['value'])) {
                    throw new SyntaxError('The fields of `object` must be read with a constant key, e.g. object["price"]');
                }

                $fields[$key->attributes['value']] = true;
            } else {
                $this->collectFields($base, $fields);
                $this->collectFields($node->nodes['attribute'], $fields);
            }

            return;
        }

        if ($this->isObjectVariable($node)) {
            throw new SyntaxError('`object` is only available through the array access of one of its fields, e.g. object["price"]');
        }

        foreach ($node->nodes as $child) {
            $this->collectFields($child, $fields);
        }
    }

    private function isObjectVariable(Node $node): bool
    {
        return ($node instanceof NameNode || $node instanceof NullCoalescedNameNode)
            && $node->attributes['name'] === self::VARIABLE_OBJECT;
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     *
     * @throws SyntaxError
     */
    private function buildObject(Concrete $object, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = isset(self::SYSTEM_FIELDS[$field])
                ? $this->toPlainValue($object->{self::SYSTEM_FIELDS[$field]}(), $field)
                : $this->normalizeField($object, $field);
        }

        return $values;
    }

    /**
     * @throws SyntaxError
     */
    private function normalizeField(Concrete $object, string $field): mixed
    {
        $fieldDefinition = $object->getClass()->getFieldDefinition($field);
        if ($fieldDefinition === null) {
            throw new SyntaxError(sprintf('The field "%s" does not exist in class "%s"', $field, $object->getClassName()));
        }

        $isCalculatedValue = $fieldDefinition instanceof CalculatedValueDefinition;
        if (!$isCalculatedValue && !$fieldDefinition instanceof NormalizerInterface) {
            throw new SyntaxError(sprintf(
                'The field "%s" (%s) cannot be used in expressions, its data type has no normalizer',
                $field,
                $fieldDefinition->getFieldType()
            ));
        }

        // the regular getter, so inheritance, the current locale of localized fields and getters of the
        // application's model class apply as they do everywhere else
        $getter = 'get' . ucfirst($field);
        if (!is_callable([$object, $getter])) {
            throw new SyntaxError(sprintf('The field "%s" cannot be read from class "%s"', $field, $object->getClassName()));
        }

        $value = $object->$getter();

        if ($isCalculatedValue) {
            // the result of another calculated value is already a plain value
            return $this->toPlainValue($value, $field);
        }

        return $this->toPlainValue(
            $fieldDefinition->normalize($value, ['object' => $object, 'fieldDefinition' => $fieldDefinition]),
            $field
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SyntaxError
     */
    private function buildData(?CalculatedValue $data): array
    {
        return [
            'fieldname' => $data?->getFieldname(),
            'ownerType' => $data?->getOwnerType(),
            'ownerName' => $data?->getOwnerName(),
            'position' => $this->toPlainValue($data?->getPosition(), 'position'),
            'index' => $this->toPlainValue($data?->getIndex(), 'index'),
            'calculatorData' => $data?->getCalculatorData(),
        ];
    }

    /**
     * An expression must never get an object, whatever a normalizer or a getter returned.
     *
     * @throws SyntaxError
     */
    private function toPlainValue(mixed $value, string $name): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->toPlainValue($item, $name);
            }

            return $value;
        }

        throw new SyntaxError(sprintf('The value of "%s" cannot be used in expressions, it is not a plain value', $name));
    }
}
