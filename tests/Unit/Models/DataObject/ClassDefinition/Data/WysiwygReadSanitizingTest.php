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

namespace Pimcore\Tests\Unit\Model\DataObject\ClassDefinition\Data;

use Pimcore\Model\DataObject\ClassDefinition\Data\Wysiwyg;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Tests\Support\Test\TestCase;

/**
 * @group unit.model.datatype.wysiwyg
 */
class WysiwygReadSanitizingTest extends TestCase
{
    private const UNSAFE = '<p>ok</p><img src="x" onerror="alert(1)"><script>alert(1)</script>';

    private function field(): Wysiwyg
    {
        $field = new Wysiwyg();
        $field->setName('description');

        return $field;
    }

    private function assertClean(?string $out): void
    {
        $this->assertNotNull($out);
        $this->assertStringNotContainsString('onerror', $out);
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringContainsString('<p>ok</p>', $out);
    }

    public function testPreGetDataSanitizesUnsavedValueOnLocalizedfield(): void
    {
        $out = $this->field()->preGetData(new Localizedfield(), ['data' => self::UNSAFE, 'language' => 'en']);
        $this->assertClean($out);
    }

    public function testGetDataForEditmodeSanitizesUnsavedValue(): void
    {
        $this->assertClean($this->field()->getDataForEditmode(self::UNSAFE));
    }

    public function testGetDiffVersionPreviewSanitizesValue(): void
    {
        $out = $this->field()->getDiffVersionPreview(self::UNSAFE);
        $this->assertIsArray($out);
        $this->assertClean($out['html']);
    }

    public function testBenignMarkupIsUnchanged(): void
    {
        $html = '<p>Hello <b>world</b></p>';
        $field = $this->field();
        $this->assertSame($html, $field->preGetData(new Localizedfield(), ['data' => $html]));
        $this->assertSame($html, $field->getDataForEditmode($html));
    }
}
