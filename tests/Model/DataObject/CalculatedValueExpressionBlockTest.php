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

namespace Pimcore\Tests\Model\DataObject;

use Pimcore;
use Pimcore\Helper\SymfonyExpression\CalculatedValueExpressionEvaluator;
use Pimcore\Model\DataObject\Data\BlockElement;
use Pimcore\Model\DataObject\Data\Hotspotimage;
use Pimcore\Model\DataObject\Service;
use Pimcore\Model\DataObject\unittestBlock;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * Block values reach an expression as arrays of the normalized block elements.
 *
 * @group model.dataobject.calculatedvalue
 */
class CalculatedValueExpressionBlockTest extends ModelTestCase
{
    private CalculatedValueExpressionEvaluator $evaluator;

    private unittestBlock $object;

    public function setUp(): void
    {
        parent::setUp();
        TestHelper::cleanUp();

        $this->evaluator = Pimcore::getContainer()->get(CalculatedValueExpressionEvaluator::class);

        $object = new unittestBlock();
        $object->setParent(Service::createFolderByPath('/blocks'));
        $object->setKey('expression-block');
        $object->setPublished(true);
        $object->setTestblock([[
            'blockinput' => new BlockElement('blockinput', 'input', 'block text'),
            'blockhotspotimage' => new BlockElement(
                'blockhotspotimage',
                'hotspotimage',
                new Hotspotimage(TestHelper::createImageAsset())
            ),
        ]]);
        $object->save();
        $this->object = $object;
    }

    public function tearDown(): void
    {
        TestHelper::cleanUp();
        parent::tearDown();
    }

    protected function setUpTestClasses(): void
    {
        $this->tester->setupPimcoreClass_Block();
    }

    public function testBlockDataCanBeRead(): void
    {
        $this->assertSame('block text', $this->evaluate('object["testblock"][0]["blockinput"]'));
        $this->assertSame('asset', $this->evaluate('object["testblock"][0]["blockhotspotimage"]["image"]["type"]'));
    }

    public function testBlockIsAPlainArray(): void
    {
        $block = $this->evaluate('object["testblock"]');

        $this->assertIsArray($block);
        array_walk_recursive(
            $block,
            fn (mixed $value) => $this->assertTrue($value === null || is_scalar($value))
        );
    }

    private function evaluate(string $expression): mixed
    {
        return $this->evaluator->evaluate($expression, $this->object);
    }
}
