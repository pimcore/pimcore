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

namespace Pimcore\Tests\Unit\Helper\SymfonyExpression;

use Codeception\Test\Unit;
use Pimcore\Helper\SymfonyExpression\CalculatedFieldExpressionLanguage;
use Pimcore\Helper\SymfonyExpression\CalculatedValueExpressionEvaluator;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\CalculatedValue;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * An expression is analyzed before anything is loaded: only constant keys of `object` are allowed, and no method
 * call or property access at all, so no live object can ever be reached from an expression.
 */
class CalculatedValueExpressionEvaluatorTest extends Unit
{
    private CalculatedValueExpressionEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->evaluator = new CalculatedValueExpressionEvaluator(new CalculatedFieldExpressionLanguage());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function referencedFieldsProvider(): iterable
    {
        yield 'no field' => ['1 + 2', []];
        yield 'one field' => ['object["price"] * 2', ['price']];
        yield 'single quotes' => ["object['price']", ['price']];
        yield 'several fields, once each' => ['object["a"] ~ object["b"] ~ object["a"]', ['a', 'b']];
        yield 'nested array access reads only the top level key' => ['object["related"]["id"]', ['related']];
        yield 'system field' => ['object["fullPath"]', ['fullPath']];
        yield 'in a function call' => ['max(object["a"], object["b"])', ['a', 'b']];
        yield 'in a condition' => ['object["a"] > 1 ? object["b"] : object["c"]', ['a', 'b', 'c']];
        yield 'null coalescing' => ['object["a"] ?? object["b"]', ['a', 'b']];
        yield 'membership' => ['"x" in object["tags"]', ['tags']];
        yield 'data keys are not object fields' => ['data["fieldname"] ~ object["a"]', ['a']];
        yield 'data with a dynamic key' => ['data["calculatorData"] ~ data["fieldname"]', []];
    }

    /**
     * @dataProvider referencedFieldsProvider
     *
     * @param list<string> $expected
     */
    public function testCollectsTheReferencedFields(string $expression, array $expected): void
    {
        $this->assertSame($expected, $this->evaluator->getReferencedFields($expression));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedExpressionProvider(): iterable
    {
        // the shapes that were possible while object and data were live objects
        yield 'getter' => ['object.getPrice()'];
        yield 'method call on a key' => ['object["href"].getDao()'];
        yield 'method call on a nested key' => ['object["href"]["id"].getDao()'];
        yield 'dao' => ['object.getDao().db'];
        yield 'reflective getter' => ['object.getObjectVar("dao")'];
        yield 'reflective getter by field name' => ['object.getValueForFieldName("dao")'];
        yield 'generic get' => ['object.get("dao")'];
        yield 'static factory with a SQL condition' => ['object.getList({"condition": "1=1"})'];
        yield 'static factory through a getter' => ['object.getValueFromParent("List", {"condition": "1=1"})'];
        yield 'static getById' => ['object.getById(1)'];
        yield 'SQL through a relation getter' => ['object.getRelationData("objects", true, "1")'];
        yield 'save' => ['object.save()'];
        yield 'delete' => ['object.delete()'];
        yield 'setter' => ['object.setInput("changed")'];
        yield 'direct __call' => ['object.__call("delete", [])'];
        yield 'getter that persists data' => ['object.getClass().getFieldDefinition("consent").getDataFromEditmode(true, object)'];
        yield 'property access' => ['object.dao'];
        yield 'property access on a key' => ['object["a"].b'];
        yield 'null-safe method call' => ['object["a"]?.getDao()'];
        yield 'method call on a function result' => ['max(object["a"], object["b"]).getDao()'];
        yield 'method call on a literal' => ['"x".getDao()'];
        yield 'method call on data' => ['data.getKeyDefinition()'];
        yield 'property access on data' => ['data.fieldname'];
        yield 'method call in a function argument' => ['max(object["a"], object.getB())'];
        yield 'method call in a condition' => ['object.isPublished() ? 1 : 2'];
        yield 'method call on an array literal element' => ['[object["a"]][0].getDao()'];
        // `object` itself must never be passed on, it would give the whole array to a function
        yield 'bare object' => ['object'];
        yield 'bare object as an argument' => ['max(object, 1)'];
        yield 'bare object in an array' => ['[object]'];
        yield 'bare object in a null coalescing' => ['object ?? 1'];
        // keys must be constants, so the fields to load are known before anything is loaded
        yield 'dynamic key from data' => ['object[data["fieldname"]]'];
        yield 'dynamic key from a field' => ['object[object["a"]]'];
        yield 'dynamic key from a concatenation' => ['object["a" ~ "b"]'];
        yield 'dynamic key in a function' => ['object[max("a", "b")]'];
        yield 'integer key' => ['object[0]'];
        // not an expression at all
        yield 'unknown variable' => ['other["a"]'];
        yield 'syntax error' => ['object["a"'];
    }

    /**
     * @dataProvider rejectedExpressionProvider
     */
    public function testRejectsExpressionsAtParseTime(string $expression): void
    {
        try {
            $this->evaluator->getReferencedFields($expression);
            $this->fail('Expected a SyntaxError for: ' . $expression);
        } catch (SyntaxError) {
            $this->addToAssertionCount(1);
        }
    }

    public function testEvaluateRejectsBeforeTouchingTheObject(): void
    {
        $object = new class() extends Concrete {
            public int $reads = 0;

            public function getId(): ?int
            {
                $this->reads++;

                return parent::getId();
            }
        };

        foreach (['object.getId()', 'object[data["fieldname"]]', 'max(object, 1)'] as $expression) {
            try {
                $this->evaluator->evaluate($expression, $object);
                $this->fail('Expected a SyntaxError for: ' . $expression);
            } catch (SyntaxError) {
            }
        }

        $this->assertSame(0, $object->reads);
    }

    public function testOnlyTheReferencedSystemFieldsAreRead(): void
    {
        $object = new class() extends Concrete {
            /** @var list<string> */
            public array $reads = [];

            public function getId(): ?int
            {
                $this->reads[] = 'id';

                return 7;
            }

            public function getKey(): ?string
            {
                $this->reads[] = 'key';

                return 'seven';
            }

            public function getFullPath(): string
            {
                $this->reads[] = 'fullPath';

                return '/seven';
            }

            public function getPublished(): bool
            {
                $this->reads[] = 'published';

                return true;
            }
        };

        $this->assertSame('7-seven', $this->evaluator->evaluate('object["id"] ~ "-" ~ object["key"]', $object));
        $this->assertSame(['id', 'key'], $object->reads);
    }

    public function testObjectAndDataAreArrays(): void
    {
        $language = new CalculatedFieldExpressionLanguage([new class() implements ExpressionFunctionProviderInterface {
            public function getFunctions(): array
            {
                return [
                    new ExpressionFunction(
                        'describe',
                        static fn (): string => '',
                        static fn (array $variables): string => get_debug_type($variables['object'])
                            . '|' . get_debug_type($variables['data'])
                    ),
                ];
            }
        }]);
        $evaluator = new CalculatedValueExpressionEvaluator($language);

        $this->assertSame('array|array', $evaluator->evaluate('describe()', new Concrete()));
    }

    public function testDataContext(): void
    {
        $data = new CalculatedValue('calc');
        $data->setContextualData('localizedfield', 'localizedfields', 3, 'en');
        $data->setCalculatorData('arg');

        $object = new Concrete();

        $this->assertSame('calc', $this->evaluator->evaluate('data["fieldname"]', $object, $data));
        $this->assertSame('localizedfield', $this->evaluator->evaluate('data["ownerType"]', $object, $data));
        $this->assertSame('localizedfields', $this->evaluator->evaluate('data["ownerName"]', $object, $data));
        $this->assertSame('en', $this->evaluator->evaluate('data["position"]', $object, $data));
        $this->assertSame(3, $this->evaluator->evaluate('data["index"]', $object, $data));
        $this->assertSame('arg', $this->evaluator->evaluate('data["calculatorData"]', $object, $data));
        $this->assertNull($this->evaluator->evaluate('data["fieldname"]', $object));
    }

    public function testConstantFunctionIsNotAvailable(): void
    {
        $this->expectException(SyntaxError::class);
        $this->evaluator->evaluate('constant("PHP_VERSION")', new Concrete());
    }
}
