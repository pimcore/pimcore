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

namespace Pimcore\Tests\Unit\DataObject\ClassDefinition\Layout;

use Codeception\Test\Unit;
use Pimcore\Model\DataObject\ClassDefinition\Layout\DynamicTextLabelInterface;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Text;
use Pimcore\Model\DataObject\Concrete;

class TextTest extends Unit
{
    public function testRendererOutputIsKeptLiteral(): void
    {
        $text = new Text();
        $text->setRenderingClass(TextTestMathRenderer::class);

        $text->enrichLayoutDefinition(null);

        $this->assertSame('<h3>path: /x/art-{{ 7*7 }}</h3>', $text->getHtml());
    }

    public function testRendererTwigTagIsKeptLiteral(): void
    {
        $text = new Text();
        $text->setRenderingClass(TextTestTagRenderer::class);

        $text->enrichLayoutDefinition(null);

        $this->assertSame('{% if true %}x{% endif %}', $text->getHtml());
    }
}

class TextTestMathRenderer implements DynamicTextLabelInterface
{
    public function renderLayoutText(string $data, ?Concrete $object, array $params): string
    {
        return '<h3>path: /x/art-{{ 7*7 }}</h3>';
    }
}

class TextTestTagRenderer implements DynamicTextLabelInterface
{
    public function renderLayoutText(string $data, ?Concrete $object, array $params): string
    {
        return '{% if true %}x{% endif %}';
    }
}
