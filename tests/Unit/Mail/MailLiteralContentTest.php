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

namespace Pimcore\Tests\Unit\Mail;

use Pimcore\Mail;
use Pimcore\Tests\Support\Test\TestCase;

class MailLiteralContentTest extends TestCase
{
    private function assertHasOptOut(Mail $mail): void
    {
        $this->assertTrue(method_exists($mail, 'disableTwigRendering'), 'disableTwigRendering() missing');
        $this->assertTrue(method_exists($mail, 'enableTwigRendering'), 'enableTwigRendering() missing');
        $this->assertTrue(method_exists($mail, 'isTwigRenderingEnabled'), 'isTwigRenderingEnabled() missing');
    }

    public function testDefaultStillRendersPlaceholders(): void
    {
        $mail = new Mail();
        $mail->html('Hi {{ name }}')->subject('Hello {{ name }}')->text('Hey {{ name }}');
        $mail->setParams(['name' => 'John']);

        $this->assertStringContainsString('Hi John', $mail->getBodyHtmlRendered());
        $this->assertSame('Hello John', $mail->getSubjectRendered());
        $this->assertSame('Hey John', $mail->getBodyTextRendered());
    }

    public function testOptOutKeepsContentLiteral(): void
    {
        $mail = new Mail();
        $this->assertHasOptOut($mail);
        $this->assertTrue($mail->isTwigRenderingEnabled());

        $mail->disableTwigRendering();
        $this->assertFalse($mail->isTwigRenderingEnabled());

        $mail->html('<p>{{ note }} {% if x %}</p>')->subject('Path {% set a = 1 %}{{ note }}')->text('T {{ note }}');
        $mail->setParams(['note' => 'N']);

        $this->assertStringContainsString('{{ note }} {% if x %}', $mail->getBodyHtmlRendered());
        $this->assertSame('Path {% set a = 1 %}{{ note }}', $mail->getSubjectRendered());
        $this->assertSame('T {{ note }}', $mail->getBodyTextRendered());
    }

    public function testOptOutSurvivesSerialization(): void
    {
        $mail = new Mail();
        $this->assertHasOptOut($mail);
        $mail->disableTwigRendering();
        $mail->html('<p>{{ note }}</p>')->subject('S {{ note }}');
        $mail->setParams(['note' => 'N']);

        $restored = unserialize(serialize($mail));

        $this->assertFalse($restored->isTwigRenderingEnabled());
        $this->assertStringContainsString('{{ note }}', $restored->getBodyHtmlRendered());
        $this->assertSame('S {{ note }}', $restored->getSubjectRendered());
    }

    public function testEnableRestoresRendering(): void
    {
        $mail = new Mail();
        $this->assertHasOptOut($mail);
        $mail->disableTwigRendering();
        $mail->enableTwigRendering();
        $mail->html('Hi {{ name }}');
        $mail->setParams(['name' => 'John']);

        $this->assertStringContainsString('Hi John', $mail->getBodyHtmlRendered());
    }
}
